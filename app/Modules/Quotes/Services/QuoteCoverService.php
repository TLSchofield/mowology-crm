<?php
/**
 * QuoteCoverService — the cover page that goes in front of a client's quotes (Tim, 2026-12-03).
 *
 * One section per property: the address, that property's open quote (newest draft / sent / viewed) and the
 * client notes on it. The owner edits the intro, each property's notes and the closing before the PDF is made,
 * so everything printed comes from the form, not straight from the database. Nothing here writes to the quotes.
 */
declare(strict_types=1);

class QuoteCoverService
{
    public function __construct(private PDO $db) {}

    /**
     * Properties for a contact (the site contact) or a company (company_properties), with each one's
     * newest open quote. Properties with no open quote are still listed so the owner can see the gap.
     *
     * @return array<int,array<string,mixed>>
     */
    public function sections(?int $contactId, ?int $companyId): array
    {
        $props = [];
        if ($contactId) {
            $st = $this->db->prepare("SELECT id, property_name, address, city, province FROM properties WHERE site_contact_id = ? ORDER BY address");
            $st->execute([$contactId]);
            $props = $st->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($companyId) {
            // Same rule as the company page: properties linked through company_properties, plus the ones whose
            // site contact is the company's primary or billing contact.
            $st = $this->db->prepare("SELECT p.id, p.property_name, p.address, p.city, p.province
                FROM properties p
                WHERE p.id IN (SELECT cp.property_id FROM company_properties cp WHERE cp.company_id = ?)
                   OR p.site_contact_id IN (SELECT c.primary_contact_id FROM companies c WHERE c.id = ? AND c.primary_contact_id IS NOT NULL
                                            UNION SELECT c2.billing_contact_id FROM companies c2 WHERE c2.id = ? AND c2.billing_contact_id IS NOT NULL)
                ORDER BY p.address");
            $st->execute([$companyId, $companyId, $companyId]);
            $props = $st->fetchAll(PDO::FETCH_ASSOC);
        }
        if (!$props) {
            return [];
        }
        $ids = array_map(static fn($p) => (int)$p['id'], $props);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->db->prepare("SELECT id, property_id, quote_number, title, status, amount, notes_customer
            FROM quotes WHERE property_id IN ($in) AND status IN ('draft','sent','viewed') ORDER BY id DESC");
        $q->execute($ids);
        return self::buildSections($props, $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Pure: pair each property with its newest open quote. $quotes must be newest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function buildSections(array $props, array $quotes): array
    {
        $newest = [];
        foreach ($quotes as $qt) {
            $pid = (int)$qt['property_id'];
            if (!isset($newest[$pid])) {
                $newest[$pid] = $qt;
            }
        }
        $out = [];
        foreach ($props as $p) {
            $qt = $newest[(int)$p['id']] ?? null;
            $addr = trim((string)$p['address']);
            $label = trim((string)($p['property_name'] ?? ''));
            $out[] = [
                'property_id'  => (int)$p['id'],
                'heading'      => $label !== '' && stripos($label, $addr) === false ? $label . ' - ' . $addr : $addr,
                'quote_id'     => $qt ? (int)$qt['id'] : null,
                'quote_number' => $qt ? (string)$qt['quote_number'] : '',
                'quote_title'  => $qt ? (string)($qt['title'] ?? '') : '',
                'total'        => $qt ? round((float)$qt['amount'], 2) : null,
                'notes'        => $qt ? trim((string)($qt['notes_customer'] ?? '')) : '',
            ];
        }
        return $out;
    }

    public static function defaultIntro(string $clientName): string
    {
        $who = trim($clientName) !== '' ? trim($clientName) : 'there';
        return "Hello {$who},\n\nThank you for the opportunity to look after your properties. Enclosed are our quotes, one for each property, with notes on what each one includes. Please review them and let us know if you have questions or would like anything changed.";
    }

    public static function defaultClosing(): string
    {
        return "We look forward to working with you.";
    }

    /**
     * Pure: clean what the form posted into the sections the PDF prints. Only property ids that belong to
     * the page are accepted (a posted id that is not in $allowed is dropped), text is trimmed and capped,
     * and a section can be left out of the PDF with its include box.
     *
     * @param array<int,int> $allowed property ids of this client
     * @return array{intro:string,closing:string,sections:array<int,array<string,mixed>>}
     */
    public static function fromForm(array $post, array $baseSections): array
    {
        $cap = static fn($v, int $n) => mb_substr(trim(str_replace(["\r\n", "\r"], "\n", (string)$v)), 0, $n);
        $notesIn = is_array($post['notes'] ?? null) ? $post['notes'] : [];
        $include = is_array($post['include'] ?? null) ? $post['include'] : [];
        $sections = [];
        foreach ($baseSections as $s) {
            $pid = (int)$s['property_id'];
            if (empty($include[$pid])) {
                continue;
            }
            $s['notes'] = array_key_exists($pid, $notesIn) ? $cap($notesIn[$pid], 5000) : $s['notes'];
            $sections[] = $s;
        }
        return [
            'intro'    => $cap($post['intro'] ?? '', 4000),
            'closing'  => $cap($post['closing'] ?? '', 1000),
            'sections' => $sections,
        ];
    }
}
