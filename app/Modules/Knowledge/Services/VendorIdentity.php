<?php
/**
 * VendorIdentity — canonical, cross-tenant identity for a vendor.
 *
 * The commons (shared vendor knowledge) is keyed by things printed on the vendor's own
 * paper, never by a tenant's row id: the GST/HST (business) number, the phone's digits,
 * the web domain, and a normalised name key. Pure functions, no DB, trade-neutral.
 *
 * No namespace / no autoloader in production: require_once and static calls.
 */
declare(strict_types=1);

final class VendorIdentity
{
    /** Words that carry no identity: legal suffixes, articles, store-number noise. */
    private const NOISE = [
        'inc', 'incorporated', 'ltd', 'limited', 'llc', 'corp', 'corporation', 'co', 'company',
        'the', 'and', '&', 'of', 'store', 'stores', 'location', 'canada', 'bc', 'ab', 'on',
    ];

    /** "Home Depot #7128" and "THE HOME DEPOT, Store 7128" → "home depot". */
    public static function nameKey(?string $name): ?string
    {
        if ($name === null) return null;
        $s = mb_strtolower(trim($name));
        if ($s === '') return null;
        $s = preg_replace('/[#№]\s*\d+|\bstore\s*\d+\b|\bno\.?\s*\d+\b/u', ' ', $s);   // store numbers
        $s = preg_replace('/[^\p{L}\p{N}& ]+/u', ' ', $s);                           // punctuation
        $words = array_filter(preg_split('/\s+/', $s), static function ($w) {
            return $w !== '' && !in_array($w, self::NOISE, true) && !preg_match('/^\d{3,}$/', $w);
        });
        $key = trim(implode(' ', $words));
        return $key === '' ? null : mb_substr($key, 0, 160);
    }

    /**
     * Words that can't identify a vendor on their own: receipt labels, payment words, place words. An alias
     * built only from these ("date:", "amount", "the", "city of", "w. broadway", "transaction red") matched
     * nearly every receipt and filed it under the wrong vendor (2026-10-15).
     */
    private const NOT_A_NAME = ['the', 'and', 'of', 'for', 'a', 'an', 'to', 'at', 'on', 'in', 'by', 'de', 'la', 'le', 'des',
        'date', 'time', 'amount', 'total', 'subtotal', 'sub', 'tax', 'gst', 'pst', 'hst', 'store', 'tel', 'phone', 'fax',
        'transaction', 'trans', 'push', 'approved', 'approval', 'debit', 'credit', 'card', 'cash', 'change', 'balance',
        'invoice', 'receipt', 'customer', 'copy', 'thank', 'thanks', 'you', 'red', 'sale', 'sales', 'item', 'items', 'qty',
        'price', 'auth', 'ref', 'visa', 'mastercard', 'interac', 'chip', 'tip', 'merchant', 'terminal', 'operator', 'cashier',
        'register', 'reg', 'account', 'acct', 'type', 'signature', 'required', 'purchase', 'payment', 'paid', 'number', 'welcome',
        'city', 'street', 'avenue', 'road', 'drive', 'broadway', 'north', 'south', 'east', 'west', 'canada', 'british', 'columbia',
        'vancouver', 'richmond', 'burnaby', 'surrey', 'delta', 'ladner', 'coquitlam', 'langley', 'kitsilano'];

    /**
     * Can this alias (or vendor name) identify a vendor on a receipt? It needs a word of 4+ letters that isn't a
     * receipt or place word, or a store number (5+ digits in a row) or phone number (10+ digits). Pure.
     */
    public static function usableAlias(?string $alias): bool
    {
        $s = mb_strtolower(trim((string)$alias));
        if ($s === '') return false;
        // A store number (an unbroken run of 5+ digits) or a phone number (10+ digits); a street number like
        // "320-507" is neither.
        if (preg_match('/\d{5,}/', $s) || strlen(preg_replace('/\D+/', '', $s)) >= 10) return true;
        foreach (preg_split('/[^\p{L}]+/u', $s) as $w) {
            if (mb_strlen($w) >= 4 && !in_array($w, self::NOT_A_NAME, true)) return true;
        }
        return false;
    }

    /** Words a receipt prints about itself, never a business name. plausibleName() fails a line made only of these. */
    private const PAPER_WORDS = ['transaction', 'record', 'receipt', 'invoice', 'tax', 'customer', 'copy', 'merchant', 'duplicate',
        'reprint', 'welcome', 'thank', 'you', 'sales', 'slip', 'order', 'statement', 'official', 'original', 'cardholder',
        'approved', 'declined', 'purchase', 'payment', 'summary', 'details', 'detail', 'bill', 'ticket', 'again', 'please', 'come',
        // field labels printed with a value after them ("DATE:", "STORE #: 43016"), and web prefixes
        'the', 'date', 'time', 'store', 'tel', 'phone', 'fax', 'amount', 'total', 'subtotal', 'sub', 'gst', 'pst', 'hst', 'www', 'http', 'https',
        'number', 'trans', 'cashier', 'clerk', 'server', 'manager', 'type', 'auth', 'ref', 'terminal', 'operator', 'cashier', 'register', 'account', 'item', 'items', 'qty', 'price', 'balance'];

    /** A line that ends on one of these is a cut-off name ("CITY OF"), not a name. */
    private const DANGLING = ['of', 'the', 'and', '&', 'at', 'for', 'in', 'on', 'to', 'by', 'de', 'du', 'des', 'la', 'le', 'les'];

    /**
     * Could this header line be a business name? Pure. False for receipt boilerplate ("TRANSACTION RECORD", "TAX INVOICE",
     * "CUSTOMER COPY"), including the same words with OCR damage ("1 ANSACTION RECORD": a leading digit, "TR" cut off),
     * for lines that are mostly digits or symbols, and for a name cut off after a preposition ("CITY OF").
     * Leading digits and symbols are ignored for the test only; callers keep the original text.
     */
    public static function plausibleName(?string $line): bool
    {
        $raw = mb_strtolower(trim((string)$line));
        if (preg_match('/^\d{1,2}[\p{L}]{1,2}$/u', $raw)) return true;   // "3M"
        $s = preg_replace('/^[^\p{L}]+/u', '', $raw);
        if ($s === '') return false;
        // An intersection address ("16&MACDONLD TWN PNTY") or a "label: value" line ("Paypoint: 01K") is not a name.
        if (preg_match('/^\d+\s*&/u', trim((string)$line)) || preg_match('/:\s*(?:\S{1,5}|\S*\d\S*)\s*$/u', $s)
            || preg_match('/(\p{L}+)\s*:\s*\S/u', $s, $lm) && in_array($lm[1], self::PAPER_WORDS, true)) return false;
        // A label with no value ("TRANS #:") or a "City, BC" line is not a name either.
        if (preg_match('/[:#]\s*$/u', $s) || preg_match('/,\s*[a-z]{2}\.?\s*$/u', $s) || preg_match('/,\s*(?:bc|ab|on|qc|mb|sk|ns|nb|nl|pe|yt|nt|nu)\b/u', $s)) return false;
        // A postal code ("V6L 2N3") or a counter label ("PUMP 6") is not a name.
        if (preg_match('/^[a-z]\d[a-z]\s?\d[a-z]\d$/u', $s) || preg_match('/^(?:pump|till|reg|register|lane|terminal|table|station|pos|kiosk|bay|cashier|clerk|operator|ticket|order|seq|batch|ref|trans)\s\d{1,4}$/u', $s)) return false;
        $letters = preg_match_all('/\p{L}/u', $s);
        $alnum = preg_match_all('/[\p{L}\p{N}]/u', $s);
        if (preg_match('/^\p{L}\s?&\s?\p{L}$/u', $s)) return true;   // "A&W", "H&M"
        if ($letters < 3 || $letters * 2 < $alnum) return false;
        // A digit inside a word is usually a misread letter ("REC0RD", "ANSACTI0N"): read it as the letter it looks like.
        $s = preg_replace_callback('/(?<=\p{L})[01358](?=\p{L})/u', static function ($m) {
            return ['0' => 'o', '1' => 'i', '3' => 'e', '5' => 's', '8' => 'b'][$m[0]];
        }, $s);
        $words = preg_split('/[^\p{L}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY);
        if (!$words) return false;
        if (in_array(end($words), self::DANGLING, true)) return false;
        if (count($words) === 1 && mb_strlen($words[0]) >= 4 && count(array_unique(preg_split('//u', $words[0], -1, PREG_SPLIT_NO_EMPTY))) <= 2) return false;   // "wwwwwwwwwwww"
        if ($words[0] === 'transaction') {   // "TRANSACTION RED", "TRANSACTION REC": whatever the OCR left of "RECORD"
            $rest = array_slice($words, 1);
            if (!array_filter($rest, static fn($w) => !self::isPaperWord($w) && !preg_match('/^re[a-z]{0,4}$/', $w))) return false;
        }
        foreach ($words as $w) {
            if (!self::isPaperWord($w)) return true;
        }
        return false;   // every word is receipt boilerplate
    }

    private static function isPaperWord(string $w): bool
    {
        if (in_array($w, self::PAPER_WORDS, true)) return true;
        $len = mb_strlen($w);
        if ($len < 5) return false;
        foreach (self::PAPER_WORDS as $p) {
            $pl = strlen($p);
            if ($pl < 6) continue;
            // OCR lost a few letters off the front or back ("ansaction", "transacti"), or garbled one.
            if ($len >= $pl - 3 && $len < $pl && mb_strpos($p, $w) !== false) return true;
            if ($len >= 7 && abs($len - $pl) <= 1 && levenshtein($w, $p) <= 1) return true;
        }
        return false;
    }

    /** Does the text carry this alias as whole words ("rona" in "RONA+ Vancouver", never in "Verona")? Pure. */
    public static function textHas(string $text, string $alias): bool
    {
        $a = trim(mb_strtolower($alias));
        if ($a === '') return false;
        return (bool)preg_match('/(?<![\p{L}\p{N}])' . preg_quote($a, '/') . '(?![\p{L}\p{N}])/iu', $text);
    }

    /**
     * Pure: does the receipt print this vendor's name or one of its usable aliases (whole words)? The test before a phone,
     * web domain or GST number read from the paper is believed to be THIS vendor's: Lordco's phone and lordco.com were
     * learned under "Costco" from a Lordco receipt saved as Costco, and then matched every Lordco receipt to Costco
     * (2026-11-06, #538).
     */
    public static function namedOnPaper(string $text, string $name, ?string $aliases = null): bool
    {
        $names = array_merge([$name], $aliases !== null && $aliases !== '' ? array_map('trim', explode(',', $aliases)) : []);
        foreach ($names as $n) {
            if ($n === '') continue;
            if (self::usableAlias($n) && self::textHas($text, $n)) return true;
            // Or its first real word: the landfill's paper prints "CITY OF / VANCOUVER", not the whole vendor name
            // "City of Vancouver Vancouver Landfill" — measured on 242 approved receipts, 29 such matches were right.
            // Two real words must both be printed ("city" + "vancouver"); a one-word name must be a usable name by itself.
            $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($n), -1, PREG_SPLIT_NO_EMPTY);
            $words = array_values(array_filter($words, static fn($w) => mb_strlen($w) >= 3
                && !in_array($w, ['the', 'and', 'les', 'des', 'inc', 'ltd', 'llc', 'corp', 'co'], true)));
            if (count($words) >= 2) {
                if (self::textHas($text, $words[0]) && self::textHas($text, $words[1])) return true;
            } elseif (count($words) === 1 && self::usableAlias($words[0]) && self::textHas($text, $words[0])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Pure: may this resolved commons vendor name a NEW local vendor for the receipt text? It must be shared or curated,
     * carry a usable name, and be proven by the paper: the same 9-digit business number, or (a phone or web domain was
     * the way in) the paper also prints the vendor's name. A phone or domain alone never creates a vendor.
     */
    public static function commonsMayNameVendor(array $kbVendor, string $ocrLower, ?string $gstOnPaper, bool $nameLineMatched = false): bool
    {
        if (!in_array($kbVendor['status'] ?? '', ['shared', 'curated'], true)) return false;
        $name = trim((string)($kbVendor['display_name'] ?? ''));
        if (strlen($name) < 3 || ctype_digit($name) || !self::usableAlias($name)) return false;
        $kbGst = (string)($kbVendor['gst_number'] ?? '');
        if ($gstOnPaper !== null && $kbGst !== '') {
            // Two business numbers that disagree are two businesses, whatever else the paper prints.
            return substr($kbGst, 0, 9) === substr($gstOnPaper, 0, 9);
        }
        // A header line of the paper itself resolved to this vendor by its name key or one of its aliases ("Southlands Nursery"
        // for "Southlands Supply Depot"): the paper names it. Two disagreeing business numbers already refused above.
        if ($nameLineMatched) return true;
        return self::namedOnPaper($ocrLower, $name);
    }

    /** Last 10 digits of a North American number; null when there aren't 10. */
    public static function phoneDigits(?string $phone): ?string
    {
        if ($phone === null) return null;
        $d = preg_replace('/\D+/', '', $phone);
        if (strlen($d) < 10) return null;
        return substr($d, -10);
    }

    /** "https://www.lawnboy.ca/shop" or "info@lawnboy.ca" → "lawnboy.ca". */
    public static function domainOf(?string $urlOrEmail): ?string
    {
        if ($urlOrEmail === null) return null;
        $s = strtolower(trim($urlOrEmail));
        if ($s === '') return null;
        if (strpos($s, '@') !== false) $s = substr($s, strrpos($s, '@') + 1);
        $s = preg_replace('#^[a-z]+://#', '', $s);
        $s = preg_replace('#[/?:].*$#', '', $s);
        $s = preg_replace('/^www\./', '', $s);
        if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $s)) return null;
        return mb_substr($s, 0, 120);
    }

    /**
     * Canadian GST/HST registration as printed on receipts: "123456789 RT0001",
     * "GST# 123456789RT0001", "BN 123456789", "GST: R123456789" (old R prefix, any line break). Returns "123456789RT0001" or the bare 9-digit BN.
     */
    public static function gstNumber(?string $text): ?string
    {
        if ($text === null || $text === '') return null;
        if (preg_match('/\b(\d{3})[\s-]?(\d{3})[\s-]?(\d{3})\s?[-]?\s?(RT)\s?(\d{4})\b/i', $text, $m)) {
            return $m[1] . $m[2] . $m[3] . 'RT' . $m[5];
        }
        // An optional "R" is the old GST registration prefix ("GST:" / "R743318321", label and number on separate lines).
        if (preg_match('/\b(?:gst|hst|gst\/hst|tps|tvh|bn|business\s*(?:no|number|#))\s*(?:reg(?:istration)?|no|number|#|:)*\s*[:#]?\s*R?\s?(\d{3})[\s-]?(\d{3})[\s-]?(\d{3})\b/i', $text, $m)) {
            return $m[1] . $m[2] . $m[3];
        }
        return null;
    }

    /**
     * Every distinct 9-digit business number a text prints (formatted or not, with or without RT0001). A receipt that
     * prints two (a customer's and a supplier's) names no vendor by number. Pure.
     * @return list<string>
     */
    public static function gstNumbers(?string $text): array
    {
        $text = (string)$text;
        $found = [];
        if (preg_match_all('/\b(\d{3})[\s-]?(\d{3})[\s-]?(\d{3})\s?-?\s?rt\s?\d{4}\b/i', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) $found[] = $x[1] . $x[2] . $x[3];
        }
        if (preg_match_all('/\b(?:gst|hst|gst\/hst|tps|tvh|bn|business\s*(?:no|number|#))\s*(?:reg(?:istration)?|no|number|#|:)*\s*[:#]?\s*r?\s?(\d{3})[\s-]?(\d{3})[\s-]?(\d{3})\b/i', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) $found[] = $x[1] . $x[2] . $x[3];
        }
        return array_values(array_unique($found));
    }

    /** The 9-digit business number inside any stored or printed form ("123-456-789 RT0001"), or null. Pure. */
    public static function businessNumber(?string $value): ?string
    {
        $d = preg_replace('/\D+/', '', (string)$value);
        return strlen($d) >= 9 ? substr($d, 0, 9) : null;
    }

    /**
     * Everything identifying we can read from a receipt. $contact is ReceiptParser's
     * extractVendorContact() output when available (phone/website/address).
     * @return array{gst_number:?string, phone_digits:?string, domain:?string, name_key:?string, display_name:?string}
     */
    public static function fromReceipt(?string $ocrText, ?string $vendorHint, array $contact = []): array
    {
        $domain = self::domainOf($contact['website'] ?? null);
        if ($domain === null && $ocrText && preg_match('/\b(?:www\.)?([a-z0-9-]+\.(?:ca|com|net|org|co|io|shop))\b/i', $ocrText, $m)) {
            $domain = self::domainOf($m[1]);
        }
        $phone = self::phoneDigits($contact['phone'] ?? null);
        if ($phone === null && $ocrText && preg_match('/\(?\b\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}\b/', $ocrText, $m)) {
            $phone = self::phoneDigits($m[0]);
        }
        return [
            'gst_number'   => self::gstNumber($ocrText),
            'phone_digits' => $phone,
            'domain'       => $domain,
            'name_key'     => self::nameKey($vendorHint),
            'display_name' => $vendorHint !== null ? trim($vendorHint) : null,
        ];
    }

    /** Stable hash for a fact value (any scalar/array), so facts dedupe across tenants. */
    public static function valueHash($value): string
    {
        if (is_array($value)) { ksort($value); $value = json_encode($value, JSON_UNESCAPED_UNICODE); }
        return substr(sha1(mb_strtolower(trim((string)$value))), 0, 40);
    }

    /** Tenants are identified in the commons only by a one-way hash of their key. */
    public static function tenantHash(string $tenantKey): string
    {
        return substr(hash('sha256', 'mw-commons|' . $tenantKey), 0, 40);
    }
}
