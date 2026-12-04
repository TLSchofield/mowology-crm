<?php
/**
 * /app/Services/Receipts/ReceiptSmartMatch.php
 * Smart Receipt Categorization Engine
 *
 * Matches OCR text against vendor directory, boosts confidence with GPS proximity,
 * and suggests accounting + GBP categories.
 *
 * Usage:
 *   require_once APP_ROOT . '/Services/Receipts/ReceiptSmartMatch.php';
 *   $suggestion = suggestReceiptMeta($ocrText, $lat, $lng, $jobId);
 *   // Returns: [
 *   //   'vendor_id' => 3, 'vendor_name' => 'Home Depot', 'vendor_confidence' => 85,
 *   //   'accounting_category' => 'Materials', 'category_confidence' => 80,
 *   //   'gbp_category' => 'Hardware store', 'gbp_confidence' => 80,
 *   //   'suggested_job_id' => null,
 *   // ]
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    require_once dirname(__DIR__, 2) . '/Core/paths.php';
}

// Keyword-to-category mapping for fallback when no vendor match.
// Category names must match EXPENSE_ACCOUNTING_CATEGORIES in ExpenseConstants.php exactly.
const CATEGORY_KEYWORDS = [
    'Fuel' => [
        'shell', 'petro', 'chevron', 'esso', 'gas', 'fuel', 'gasoline',
        'diesel', 'unleaded', 'pump', 'litre', 'gallon',
    ],
    'Materials' => [
        'lumber', 'soil', 'mulch', 'gravel', 'sand', 'fertilizer', 'seed',
        'sod', 'plants', 'shrub', 'tree', 'fastener', 'screw', 'nail',
        'cement', 'concrete', 'paver', 'stone', 'topsoil', 'compost',
        'bark', 'edging', 'landscape fabric', 'weed barrier',
    ],
    'Tools/Equipment' => [
        'rental', 'hire', 'tool', 'equipment', 'blade', 'trimmer',
        'mower', 'blower', 'chainsaw', 'drill', 'saw', 'compactor',
    ],
    'Disposal/Dump' => [
        'landfill', 'transfer station', 'waste', 'dump', 'disposal',
        'recycling', 'tipping fee', 'green waste', 'yard waste', 'composting',
    ],
    'Licenses/Permits' => [
        'permit', 'license fee', 'licence fee', 'municipal fee', 'city fee',
        'business license', 'occupancy permit',
    ],
    'Repairs/Maintenance' => [
        'repair', 'maintenance', 'service', 'oil change', 'mechanic',
        'brake', 'tire', 'filter',
    ],
    'Vehicle' => [
        'auto parts', 'napa', 'lordco', 'automotive', 'car wash',
    ],
    'Meals' => [
        'restaurant', 'coffee', 'tim hortons', 'starbucks', 'subway',
        'mcdonalds', 'food', 'lunch', 'breakfast', 'dinner',
    ],
    'Office/Admin' => [
        'staples', 'office', 'paper', 'ink', 'printer', 'postage',
    ],
    'Safety' => [
        'safety', 'ppe', 'gloves', 'boots', 'helmet', 'vest',
        'hard hat', 'first aid',
    ],
];

// GBP category keywords (vendor type)
const GBP_KEYWORDS = [
    'Garden center/nursery'      => ['garden', 'nursery', 'plant', 'art knapp', 'gardenworks'],
    'Hardware store'             => ['hardware', 'home depot', 'lowes', 'rona', 'canadian tire'],
    'Building materials'         => ['building supply', 'lumber', 'cement'],
    'Equipment rental'           => ['rental', 'sunbelt', 'united rentals'],
    'Gas station'                => ['shell', 'petro', 'chevron', 'esso', 'gas station', 'fuel'],
    'Waste disposal/landfill'    => ['landfill', 'transfer station', 'waste', 'dump'],
    'Restaurant/food'            => ['restaurant', 'coffee', 'cafe', 'tim hortons', 'starbucks'],
    'Office supply'              => ['staples', 'office', 'print'],
    'Auto parts'                 => ['auto parts', 'napa', 'lordco', 'automotive'],
    'Wholesale store'            => ['costco', 'wholesale'],
];

/**
 * Suggest vendor, accounting category, and GBP category from OCR text + GPS.
 *
 * @param string|null $ocrText  Raw OCR text from receipt
 * @param float|null  $lat      GPS latitude at upload
 * @param float|null  $lng      GPS longitude at upload
 * @param int|null    $jobId    Linked job ID (for context-based suggestions)
 * @param array|null  $parsed   Parsed receipt fields (for line-item category inference)
 * @return array Suggestion with confidence scores
 */
function suggestReceiptMeta(?string $ocrText, ?float $lat, ?float $lng, ?int $jobId = null, ?array $parsed = null): array
{
    $result = [
        'vendor_id'            => null,
        'vendor_name'          => null,
        'vendor_confidence'    => 0,
        'accounting_category'  => null,
        'category_confidence'  => 0,
        'gbp_category'         => null,
        'gbp_confidence'       => 0,
        'suggested_job_id'     => $jobId,
        'match_details'        => [],
    ];

    if (empty($ocrText)) {
        return $result;
    }

    $ocrLower = strtolower($ocrText);
    $db = getDB();

    // ── Step 1: Match against vendor directory ──────────────────────
    $vendorMatch = matchVendorFromOcr($ocrLower, $db);
    if ($vendorMatch) {
        $result['vendor_id']         = $vendorMatch['id'];
        $result['vendor_name']       = $vendorMatch['name'];
        $result['vendor_confidence'] = $vendorMatch['confidence'];
        $result['vendor_gst_exempt'] = !empty($vendorMatch['gst_exempt']);
        $result['vendor_pst_exempt'] = !empty($vendorMatch['pst_exempt']);
        $result['match_details'][]   = $vendorMatch['reason'];

        // Use vendor defaults for categories
        if (!empty($vendorMatch['default_accounting_category'])) {
            $result['accounting_category'] = $vendorMatch['default_accounting_category'];
            $result['category_confidence'] = $vendorMatch['confidence'];
        }
        if (!empty($vendorMatch['default_gbp_category'])) {
            $result['gbp_category']  = $vendorMatch['default_gbp_category'];
            $result['gbp_confidence'] = $vendorMatch['confidence'];
        }

        // Patch missing category from OCR context when vendor record has no default —
        // e.g. City of Vancouver with green waste / landfill text → Disposal/Dump.
        if (empty($result['accounting_category'])) {
            $nameLower = strtolower($vendorMatch['name'] ?? '');
            if (
                stripos($nameLower, 'landfill') !== false ||
                stripos($ocrLower, 'green waste') !== false ||
                stripos($ocrLower, 'yard waste') !== false ||
                stripos($ocrLower, 'landfill') !== false ||
                stripos($ocrLower, 'transfer station') !== false
            ) {
                $result['accounting_category'] = 'Disposal/Dump';
                $result['category_confidence'] = 70;
            } elseif (
                stripos($ocrLower, 'permit') !== false ||
                stripos($ocrLower, 'license fee') !== false ||
                stripos($ocrLower, 'municipal') !== false
            ) {
                $result['accounting_category'] = 'Licenses/Permits';
                $result['category_confidence'] = 65;
            }
        }
    }

    // ── Step 1b: Learned store location names the vendor the text couldn't ──
    if (!$result['vendor_id'] && $lat !== null && $lng !== null) {
        $store = nearestKnownStore($db, $lat, $lng);
        if ($store) {
            $result['vendor_id']         = (int)$store['vendor_id'];
            $result['vendor_name']       = $store['vendor_name'];
            $result['vendor_confidence'] = 55;
            $result['vendor_gst_exempt'] = !empty($store['gst_exempt']);
            $result['vendor_pst_exempt'] = !empty($store['pst_exempt']);
            $result['match_details'][]   = sprintf('Store location: %d m away%s', $store['meters'],
                $store['receipts_seen'] > 0 ? ", bought here {$store['receipts_seen']}×" : '');
            if (!empty($store['default_accounting_category'])) {
                $result['accounting_category'] = $store['default_accounting_category'];
                $result['category_confidence'] = 50;
            }
            if (!empty($store['default_gbp_category'])) {
                $result['gbp_category']  = $store['default_gbp_category'];
                $result['gbp_confidence'] = 50;
            }
        }
    }

    // ── Step 2: GPS proximity boost ─────────────────────────────────
    if ($lat !== null && $lng !== null && $result['vendor_id']) {
        $gpsBoost = checkVendorProximity($result['vendor_id'], $lat, $lng, $db);
        if ($gpsBoost > 0) {
            $result['vendor_confidence'] = min(100, $result['vendor_confidence'] + $gpsBoost);
            $result['category_confidence'] = min(100, $result['category_confidence'] + $gpsBoost);
            $result['match_details'][] = "GPS within range (+{$gpsBoost})";
        }
    }

    // ── Step 2b: Vendor accuracy routing ─────────────────────────────
    if ($result['vendor_id']) {
        $accuracyInfo = getVendorAccuracyRouting($result['vendor_id'], $db);
        if ($accuracyInfo) {
            $result['vendor_accuracy_rate'] = $accuracyInfo['accuracy_rate'];
            $result['vendor_total_receipts'] = $accuracyInfo['total_receipts'];

            if ($accuracyInfo['accuracy_rate'] > 80 && $accuracyInfo['total_receipts'] >= 3) {
                $result['vendor_confidence'] = min(100, $result['vendor_confidence'] + 10);
                $result['match_details'][] = sprintf('High accuracy vendor (%.0f%%, +10)', $accuracyInfo['accuracy_rate']);
            } elseif ($accuracyInfo['accuracy_rate'] < 50 && $accuracyInfo['total_receipts'] >= 3) {
                $result['vendor_confidence'] = max(0, $result['vendor_confidence'] - 15);
                $result['low_accuracy_warning'] = true;
                $result['match_details'][] = sprintf('Low accuracy vendor (%.0f%%, -15)', $accuracyInfo['accuracy_rate']);
            }
        }
    }

    // ── Step 3: Keyword fallback for category ───────────────────────
    if (empty($result['accounting_category'])) {
        $kwMatch = matchCategoryByKeywords($ocrLower);
        if ($kwMatch) {
            $result['accounting_category'] = $kwMatch['category'];
            $result['category_confidence'] = $kwMatch['confidence'];
            $result['match_details'][]     = 'Keyword match: ' . $kwMatch['keyword'];
        }
    }

    if (empty($result['gbp_category'])) {
        $gbpMatch = matchGbpByKeywords($ocrLower);
        if ($gbpMatch) {
            $result['gbp_category']  = $gbpMatch['category'];
            $result['gbp_confidence'] = $gbpMatch['confidence'];
        }
    }

    // ── Line item → category inference ────────────────────────────────
    // If category is still unknown or low-confidence, derive it from extracted
    // line item names. Helpful for new vendors and general stores (e.g., Costco
    // selling landscaping materials should still suggest "Materials").
    if ((!empty($parsed['line_items']) || !empty($parsed['product_matches'])) &&
        (empty($result['accounting_category']) || $result['category_confidence'] < 60)
    ) {
        $allItems = array_merge($parsed['line_items'] ?? [], $parsed['product_matches'] ?? []);
        $lineItemText = strtolower(implode(' ', array_column($allItems, 'name')));
        if (!empty($lineItemText)) {
            foreach (CATEGORY_KEYWORDS as $cat => $keywords) {
                foreach ($keywords as $kw) {
                    if (strpos($lineItemText, $kw) !== false) {
                        $result['accounting_category']        = $cat;
                        $result['category_confidence']        = 65;
                        $result['category_from_line_items']   = true;
                        $result['match_details'][]            = 'Line item keyword: ' . $kw;
                        break 2;
                    }
                }
            }
        }
    }

    return $result;
}

/**
 * Match vendor from OCR text against the vendors table aliases.
 *
 * @param string $ocrLower Lowercase OCR text
 * @param PDO    $db
 * @return array|null Matched vendor data with confidence, or null
 */
/**
 * Vendor tax exemptions on a parsed receipt (Tim, 2026-11-19: City of Vancouver landfill charges no PST or GST).
 * A vendor flagged pst_exempt gets PST 0.00; once no tax is left to find (GST exempt or printed, PST exempt or
 * printed) a receipt with only a total gets subtotal = total, so the review screen can confirm it instead of asking
 * for tax lines that cannot exist. Call after the GST-exempt override. Never overwrites a printed amount.
 */
function applyVendorPstExempt(array $parsed, array $suggestions): array
{
    if (empty($suggestions['vendor_pst_exempt'])) {
        return $parsed;
    }
    // A PST amount actually printed on the receipt always wins over a vendor flag.
    $printedPst = isset($parsed['pst']) && is_numeric($parsed['pst']) && (float)$parsed['pst'] > 0 && empty($parsed['pst_estimated']);
    if ($printedPst) {
        return $parsed;
    }
    $parsed['pst'] = '0.00';
    $parsed['pst_exempt'] = true;
    $gstDone = !empty($parsed['gst_exempt']) || (isset($parsed['gst']) && $parsed['gst'] !== null && $parsed['gst'] !== '' && empty($parsed['gst_estimated']));
    if ($gstDone && empty($parsed['subtotal']) && !empty($parsed['total'])) {
        $parsed['subtotal'] = number_format(max(0.0, (float)$parsed['total'] - (float)($parsed['gst'] ?? 0)), 2, '.', '');
    }
    return $parsed;
}

function matchVendorFromOcr(string $ocrLower, PDO $db): ?array
{
    try {
        $stmt = $db->query("
            SELECT id, name, aliases, default_accounting_category, default_gbp_category, phone, gst_exempt, pst_exempt
            FROM vendors
            WHERE is_active = 1
            ORDER BY id
        ");
        $vendors = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('matchVendorFromOcr error: ' . $e->getMessage());
        return null;
    }

    $bestMatch = null;
    $bestScore = 0;

    // Phones printed on the receipt, separators stripped ("604-555-1234" → 6045551234).
    // Comparing the vendor's digits against the raw text only matched receipts that
    // print the number without separators.
    if (!function_exists('extractPhoneNumbers')) {
        require_once __DIR__ . '/ReceiptParser.php';
    }
    $ocrPhones = extractPhoneNumbers($ocrLower);

    // ── This tenant's own vendor with the GST number printed on the paper: the business itself, decisive alone.
    $gstHit = matchVendorByGstNumber($ocrLower, $db);
    if ($gstHit !== null) {
        return $gstHit;
    }

    // ── The commons first: what the receipt itself prints (GST number, phone, domain) resolves
    //    to a canonical vendor shared across tenants; if this install has that vendor linked,
    //    that is the strongest evidence there is (95). Fails soft to the local matching below.
    $kbHit = kbResolveVendorFromOcr($ocrLower, $ocrPhones, $db);
    if ($kbHit !== null) {
        return $kbHit;
    }

    if (!class_exists('VendorIdentity')) require_once dirname(__DIR__, 2) . '/Modules/Knowledge/Services/VendorIdentity.php';
    foreach ($vendors as $vendor) {
        $score = 0;
        $reason = '';

        // Check vendor name — whole words, and only a name that can identify a vendor (a vendor named "AMOUNT"
        // or "DATE:" matched nearly every receipt; 2026-10-15).
        if (VendorIdentity::usableAlias($vendor['name']) && VendorIdentity::textHas($ocrLower, (string)$vendor['name'])) {
            $score = 60;
            $reason = 'Name match: ' . $vendor['name'];
        }

        // Check aliases
        if ($score === 0 && !empty($vendor['aliases'])) {
            $aliases = array_map('trim', explode(',', $vendor['aliases']));
            foreach ($aliases as $alias) {
                if (empty($alias) || !VendorIdentity::usableAlias($alias)) continue;
                if (VendorIdentity::textHas($ocrLower, $alias)) {
                    $score = 60;
                    $reason = 'Alias match: ' . $alias;
                    break;
                }
            }
        }

        // Check phone number match (strong signal)
        if (!empty($vendor['phone'])) {
            $cleanPhone = preg_replace('/\D/', '', $vendor['phone']);
            $last10     = strlen($cleanPhone) >= 10 ? substr($cleanPhone, -10) : null;
            // Only when the paper names this vendor: a phone learned from a misfiled receipt sent every Lordco receipt to
            // Costco through the commons (2026-11-06); this is the same door on the local vendor list.
            if ((($last10 !== null && in_array($last10, $ocrPhones, true))
                || (strlen($cleanPhone) >= 7 && strpos($ocrLower, $cleanPhone) !== false))
                && VendorIdentity::namedOnPaper($ocrLower, (string)$vendor['name'], $vendor['aliases'] ?? null)) {
                $score = max($score, 80);
                $reason = 'Phone match: ' . $vendor['phone'];
            }
        }

        if ($score > $bestScore) {
            $bestScore = $score;
            $bestMatch = array_merge($vendor, [
                'confidence' => $score,
                'reason'     => $reason,
            ]);
        }
    }

    return $bestMatch;
}

/**
 * The active local vendor whose saved GST/HST number is the one printed on the receipt (compared on the 9-digit
 * business number). Decisive alone (confidence 90), but only when exactly one vendor has that number and the
 * numbers agree: a different number is a different business and never matches. Returns a matchVendorFromOcr()-shaped
 * row, or null.
 */
function matchVendorByGstNumber(string $ocrLower, PDO $db): ?array
{
    try {
        if (!class_exists('VendorIdentity')) require_once dirname(__DIR__, 2) . '/Modules/Knowledge/Services/VendorIdentity.php';
        $gst = VendorIdentity::gstNumber($ocrLower);
        if ($gst === null) return null;
        $bn = substr($gst, 0, 9);
        // Every business number the paper prints: a customer's and a supplier's number together decide nothing.
        if (count(VendorIdentity::gstNumbers($ocrLower)) > 1) return null;
        $rows = $db->query("SELECT id, name, aliases, default_accounting_category, default_gbp_category, phone, gst_exempt, pst_exempt, gst_number
                            FROM vendors WHERE is_active = 1 AND gst_number IS NOT NULL AND gst_number <> ''")->fetchAll(PDO::FETCH_ASSOC);
        $hits = [];
        foreach ($rows as $r) {
            // "123-456-789 RT0001", "123456789RT0001", "123456789": the first nine digits are the business number.
            $digits = preg_replace('/\D+/', '', (string)$r['gst_number']);
            if (strlen($digits) >= 9 && substr($digits, 0, 9) === $bn) $hits[] = $r;
        }
        if (count($hits) !== 1) return null;   // none, or two vendors share the number: leave it to the other evidence
        $v = $hits[0];
        unset($v['gst_number']);
        return array_merge($v, ['confidence' => 90, 'reason' => 'GST number match: ' . $gst]);
    } catch (Throwable $e) {
        return null;   // no gst_number column here (older schema): the other matching decides
    }
}

/**
 * Resolve the receipt through the vendor knowledge commons (app/Modules/Knowledge).
 * Returns a matchVendorFromOcr()-shaped row for a LINKED local vendor, or null.
 * A commons vendor with no local row is left to the caller (gateVendorAutoCreation
 * will create it with the commons' identity and the bridged default category).
 */
function kbResolveVendorFromOcr(string $ocrLower, array $ocrPhones, PDO $db): ?array
{
    try {
        $kbFile = APP_ROOT . '/Modules/Knowledge/Services/VendorKnowledgeService.php';
        if (!defined('APP_ROOT') || !is_file($kbFile)) return null;
        require_once $kbFile;
        $kb = new VendorKnowledgeService($db);
        if (!$kb->ready()) return null;
        $identity = [
            'gst_number'   => VendorIdentity::gstNumber($ocrLower),
            'phone_digits' => $ocrPhones[0] ?? null,
            'domain'       => preg_match('/\b(?:www\.)?([a-z0-9-]+\.(?:ca|com|net|org|co|io|shop))\b/', $ocrLower, $m) ? VendorIdentity::domainOf($m[1]) : null,
        ];
        if (!array_filter($identity)) return null;
        $kbv = $kb->resolve($identity);
        if (!$kbv) return null;
        $localId = $kb->localVendorFor((int)$kbv['id']);
        if (!$localId) return null;
        $s = $db->prepare("SELECT id, name, aliases, default_accounting_category, default_gbp_category, phone, gst_exempt, pst_exempt FROM vendors WHERE id = ? AND is_active = 1");
        $s->execute([$localId]);
        $v = $s->fetch(PDO::FETCH_ASSOC);
        if (!$v) return null;
        // A GST number is the business itself; a phone or web domain is believed only when the paper also names the
        // vendor (a wrongly learned phone sent every Lordco receipt to Costco, 2026-11-06). Else local matching decides.
        $byGst = $identity['gst_number'] && !empty($kbv['gst_number']) && $kbv['gst_number'] === $identity['gst_number'];
        if (!$byGst && !VendorIdentity::namedOnPaper($ocrLower, (string)$v['name'], $v['aliases'] ?? null)
            && !VendorIdentity::namedOnPaper($ocrLower, (string)($kbv['display_name'] ?? ''))) {
            return null;
        }
        $by = $byGst ? 'GST number' : ($identity['phone_digits'] ? 'phone' : 'web domain');
        return array_merge($v, ['confidence' => 95, 'reason' => 'Commons match by ' . $by . ': ' . $v['name'], 'kb_vendor_id' => (int)$kbv['id']]);
    } catch (Throwable $e) {
        error_log('kbResolveVendorFromOcr: ' . $e->getMessage());
        return null;
    }
}

/**
 * A trusted commons identity that may name a newly-created local vendor.
 * Creation is allowed on a GST number alone, or on a phone / web domain ONLY when the paper also prints the
 * vendor's name (VendorIdentity::commonsMayNameVendor). A phone alone never creates: a phone learned from a
 * misfiled receipt once sent every Lordco receipt to Costco (2026-11-06). Before 2026-11-27 only the GST door
 * existed, so a vendor whose ticket prints no GST number (the City of Vancouver landfill) was never created from
 * the commons for a new business: the tenant got the first line of the logo ("CITY OF") as a bare vendor.
 */
function kbCommonsVendorForCreation(string $ocrText, PDO $db, ?VendorKnowledgeService $service = null): ?array
{
    try {
        $lower = strtolower($ocrText);
        $gst = VendorIdentity::gstNumber($lower);

        $kbFile = APP_ROOT . '/Modules/Knowledge/Services/VendorKnowledgeService.php';
        if (!is_file($kbFile)) return null;
        require_once $kbFile;

        $service = $service ?? new VendorKnowledgeService($db);
        $vendor = null;
        if ($gst !== null) {
            // Same business number whether printed as 123456789 or 123456789RT0001: compare the 9-digit BN.
            $bn = substr($gst, 0, 9);
            $vendor = $service->resolve(['gst_number' => $bn]) ?: ($bn !== $gst ? $service->resolve(['gst_number' => $gst]) : null);
            if ($vendor && substr((string)($vendor['gst_number'] ?? ''), 0, 9) !== $bn) $vendor = null;
        }
        if (!$vendor) {
            if (!function_exists('extractPhoneNumbers')) require_once __DIR__ . '/ReceiptParser.php';
            $phones = extractPhoneNumbers($lower);
            $domain = preg_match('/\b(?:www\.)?([a-z0-9-]+\.(?:ca|com|net|org|co|io|shop))\b/', $lower, $m) ? VendorIdentity::domainOf($m[1]) : null;
            // The same identity (so the same cached answer) kbResolveVendorFromOcr() asked the commons for.
            $ident = array_filter(['phone_digits' => $phones[0] ?? null, 'domain' => $domain]);
            if ($ident) $vendor = $service->resolve($ident);
        }
        // Nothing by number, phone or web: the paper's own header lines by name key or alias (the commons knows other spellings).
        $byName = false;
        if (!$vendor) {
            $tried = 0;
            foreach (preg_split('/\R/', $ocrText) as $line) {
                $line = trim($line);
                if ($line === '' || !VendorIdentity::plausibleName($line) || !VendorIdentity::usableAlias($line)) continue;
                $key = VendorIdentity::nameKey($line);
                if ($key === null || strlen($key) < 6) continue;
                if (++$tried > 4) break;
                if ($vendor = $service->resolve(['name_key' => $key])) { $byName = true; break; }
            }
        }
        if (!$vendor || !VendorIdentity::commonsMayNameVendor($vendor, $lower, $gst, $byName)) return null;
        $bn = substr((string)($vendor['gst_number'] ?? ''), 0, 9);

        $name = trim((string)($vendor['display_name'] ?? ''));

        if ($bn !== '') {
            $s = $db->prepare("SELECT id FROM vendors WHERE gst_number LIKE ? AND is_active = 1 LIMIT 1");
            $s->execute([$bn . '%']);
            if ($s->fetchColumn()) return null;
        }

        try { $db->query("SELECT kb_vendor_id FROM vendors WHERE 1 = 0"); $hasKbVendorId = true; } catch (Throwable $e) { $hasKbVendorId = false; }
        if ($hasKbVendorId) {
            $s = $db->prepare("SELECT id FROM vendors WHERE kb_vendor_id = ? AND is_active = 1 LIMIT 1");
            $s->execute([(int)$vendor['id']]);
            if ($s->fetchColumn()) return null;
        }

        return [
            'name' => $name,
            'kb_vendor_id' => (int)$vendor['id'],
            'identity' => [
                'gst_number' => $vendor['gst_number'] ?? null,   // the commons vendor's own number, never the paper's
                'phone_digits' => $vendor['phone_digits'] ?? null,
                'domain' => $vendor['domain'] ?? null,
                'name_key' => $vendor['name_key'] ?? VendorIdentity::nameKey($name),
            ],
        ];
    } catch (Throwable $e) {
        error_log('kbCommonsVendorForCreation: ' . $e->getMessage());
        return null;
    }
}

/**
 * Nothing local matched: if the commons knows this vendor (by business number, phone, web address, or a header line's
 * name or alias; shared or curated only, never a candidate, never against a different GST number on the paper), make
 * the local vendor from it (name, aliases, GST number, phone, bridged category, tax treatment, commons link; one
 * adoption at a time, an existing hand-typed twin is linked instead) and file the receipt under it. The commons is only
 * read. Works for a brand-new business with no vendors, and when the header read gave no usable name.
 * @return array the suggestions, with the vendor set when one was adopted (vendor_from_commons = true)
 */
function kbAdoptVendorIntoSuggestions(string $ocrText, PDO $db, array $suggestions, ?VendorKnowledgeService $service = null): array
{
    try {
        $kbFile = APP_ROOT . '/Modules/Knowledge/Services/VendorKnowledgeService.php';
        if (is_file($kbFile)) require_once $kbFile;
        $kb = kbCommonsVendorForCreation($ocrText, $db, $service);
        if ($kb === null || empty($kb['kb_vendor_id'])) return $suggestions;
        $svc = $service ?? new VendorKnowledgeService($db);
        $r = $svc->adoptCommonsVendor((int)$kb['kb_vendor_id']);
        if ($r === null || empty($r['vendor_id'])) return $suggestions;
        $s = $db->prepare("SELECT id, name, default_accounting_category, default_gbp_category, gst_exempt, pst_exempt FROM vendors WHERE id = ? AND is_active = 1");
        $s->execute([(int)$r['vendor_id']]);
        $v = $s->fetch(PDO::FETCH_ASSOC);
        if (!$v) return $suggestions;
        $suggestions['vendor_id'] = (int)$v['id'];
        $suggestions['vendor_name'] = $v['name'];
        $suggestions['vendor_confidence'] = 85;
        $suggestions['vendor_gst_exempt'] = !empty($v['gst_exempt']);
        $suggestions['vendor_pst_exempt'] = !empty($v['pst_exempt']);
        $suggestions['vendor_from_commons'] = true;
        $suggestions['vendor_auto_created'] = !empty($r['created']);
        $suggestions['match_details'][] = 'Known from the shared vendor list: ' . $v['name'];
        if (!empty($v['default_accounting_category']) && empty($suggestions['accounting_category'])) {
            $suggestions['accounting_category'] = $v['default_accounting_category'];
            $suggestions['category_confidence'] = 85;
        }
        if (!empty($v['default_gbp_category']) && empty($suggestions['gbp_category'])) {
            $suggestions['gbp_category'] = $v['default_gbp_category'];
            $suggestions['gbp_confidence'] = 85;
        }
    } catch (Throwable $e) {
        error_log('kbAdoptVendorIntoSuggestions: ' . $e->getMessage());
    }
    return $suggestions;
}

/** Pick the trusted commons name when present, otherwise retain the OCR fallback. */
function kbPickCreationName(?string $hint, ?array $commons): string
{
    return LocalVendorKnowledgeStore::creationName($hint, $commons);
}

/**
 * Check if GPS coordinates are within range of a vendor's known locations.
 *
 * @return int Confidence boost (0 if no match, 30 if within 500m)
 */
function checkVendorProximity(int $vendorId, float $lat, float $lng, PDO $db): int
{
    try {
        $stmt = $db->prepare("
            SELECT lat, lng FROM vendor_locations
            WHERE vendor_id = ? AND lat IS NOT NULL AND lng IS NOT NULL
        ");
        $stmt->execute([$vendorId]);
        $locations = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($locations as $loc) {
            $distance = haversineDistance($lat, $lng, (float)$loc['lat'], (float)$loc['lng']);
            if ($distance <= 0.5) { // Within 500 meters
                return 30;
            }
            if ($distance <= 2.0) { // Within 2 km
                return 15;
            }
        }
    } catch (Throwable $e) {
        error_log('checkVendorProximity error: ' . $e->getMessage());
    }

    return 0;
}

/**
 * Calculate distance between two GPS coordinates in kilometers (Haversine formula).
 */
function haversineDistance(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $earthRadius = 6371; // km

    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);

    $a = sin($dLat / 2) * sin($dLat / 2)
       + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
       * sin($dLng / 2) * sin($dLng / 2);

    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

    return $earthRadius * $c;
}

/**
 * Match accounting category by keyword search in OCR text.
 *
 * @return array|null ['category' => string, 'confidence' => int, 'keyword' => string]
 */
function matchCategoryByKeywords(string $ocrLower): ?array
{
    foreach (CATEGORY_KEYWORDS as $category => $keywords) {
        foreach ($keywords as $keyword) {
            if (stripos($ocrLower, $keyword) !== false) {
                return [
                    'category'   => $category,
                    'confidence' => 40,
                    'keyword'    => $keyword,
                ];
            }
        }
    }
    return null;
}

/**
 * Match GBP category by keyword search in OCR text.
 *
 * @return array|null ['category' => string, 'confidence' => int]
 */
function matchGbpByKeywords(string $ocrLower): ?array
{
    foreach (GBP_KEYWORDS as $category => $keywords) {
        foreach ($keywords as $keyword) {
            if (stripos($ocrLower, $keyword) !== false) {
                return [
                    'category'   => $category,
                    'confidence' => 35,
                ];
            }
        }
    }
    return null;
}


/**
 * Suggest matching job(s) from today's/tomorrow's schedule based on GPS + crew + time.
 *
 * Scores calendar_stops by:
 *   - GPS proximity (receipt lat/lng vs property lat/lng): +50 within 200m, +30 within 1km, +10 within 5km
 *   - Crew match (user assigned to stop): +20
 *   - Time proximity (receipt time vs estimated_arrival): +20 within 1hr, +10 within 3hr
 *   - Status boost (stop in_progress): +15
 *
 * Returns top 3 ranked suggestions with contact/property info.
 *
 * @param int        $userId  Current logged-in user ID
 * @param float|null $lat     GPS latitude at receipt upload
 * @param float|null $lng     GPS longitude at receipt upload
 * @return array Array of job suggestions, each with score and match_reasons
 */
function suggestJobFromSchedule(int $userId, ?float $lat, ?float $lng, ?string $purchaseDate = null, ?string $purchaseTime = null): array
{
    try {
        // Load plan functions for getCalendarStops()
        require_once APP_ROOT . '/Modules/Jobs/Services/PlanFunctions.php';

        // With the receipt's own date, match that day's schedule; with its printed time
        // too, match against the visits around the moment of purchase. Without either,
        // fall back to today/tomorrow against the upload time (the original behaviour).
        $purchaseDate = receiptMatchDate($purchaseDate);
        $anchorIsPurchase = false;
        if ($purchaseDate !== null) {
            $from = $to = $purchaseDate;
            $anchor = ($purchaseTime !== null && preg_match('/^\d{2}:\d{2}$/', $purchaseTime))
                ? strtotime($purchaseDate . ' ' . $purchaseTime) : null;
            $anchorIsPurchase = $anchor !== null && $anchor !== false;
            if (!$anchorIsPurchase) $anchor = null;
        } else {
            $from = date('Y-m-d');
            $to = date('Y-m-d', strtotime('+1 day'));
            $anchor = time();
        }

        // All crews' stops (no crew filter — we score crew ourselves)
        $calendarData = getCalendarStops($from, $to);

        $db = getDB();
        $scored = [];

        foreach ($calendarData as $date => $stops) {
            foreach ($stops as $stopId => $stop) {
                $m = scoreStopForReceipt($stop, (string)$date, $userId, $lat, $lng, $anchor, $anchorIsPurchase, $purchaseDate !== null);
                $score = $m['score'];
                $reasons = $m['reasons'];

                // Date-only matches need a second signal — "same day" alone would list
                // every stop that day.
                if ($score > ($purchaseDate !== null ? 10 : 0)) {
                    // Look up contact_id from property
                    $contactId = null;
                    if (!empty($stop['property_id'])) {
                        $stmt = $db->prepare("SELECT site_contact_id FROM properties WHERE id = ?");
                        $stmt->execute([$stop['property_id']]);
                        $contactId = $stmt->fetchColumn() ?: null;
                    }

                    // Get the first visit for plan info
                    $firstVisit = $stop['visits'][0] ?? [];

                    $scored[] = [
                        // Fields required by iOS JobSuggestion struct
                        'id'               => (int)($firstVisit['plan_id'] ?? $stopId),
                        'plan_number'      => $firstVisit['plan_number'] ?? null,
                        'service_type'     => $firstVisit['service_type'] ?? null,
                        'address'          => $stop['property_address'] ?? null,
                        // Additional context fields
                        'stop_id'          => (int)$stopId,
                        'property_id'      => (int)($stop['property_id'] ?? 0),
                        'property_city'     => $stop['property_city'] ?? '',
                        'contact_name'      => $stop['contact_name'] ?? '',
                        'contact_id'        => $contactId ? (int)$contactId : null,
                        'company_name'      => $stop['company_name'] ?? '',
                        'plan_id'           => (int)($firstVisit['plan_id'] ?? 0),
                        'plan_title'        => $firstVisit['plan_title'] ?? '',
                        'visit_id'          => (int)($firstVisit['visit_id'] ?? 0),
                        'stop_date'         => $date,
                        'score'             => $score,
                        'match_reasons'     => $reasons,
                        '_start'            => $m['start'],
                        '_crew'             => $m['crew'],
                    ];
                }
            }
        }

        // Supplies are usually bought on the way to the job: the purchaser's first stop
        // starting within 3h after the purchase gets the strongest time signal.
        if ($anchorIsPurchase) {
            $next = nextStopAfterPurchase($scored, (int)$anchor);
            if ($next !== null) {
                $scored[$next]['score'] += 20;
                $scored[$next]['match_reasons'][] = 'Next stop after purchase';
            }
        }
        foreach ($scored as &$row) {
            unset($row['_start'], $row['_crew']);
        }
        unset($row);

        // Sort by score descending, return top 3
        usort($scored, function ($a, $b) { return $b['score'] - $a['score']; });
        return array_slice($scored, 0, 3);

    } catch (Throwable $e) {
        error_log('suggestJobFromSchedule error: ' . $e->getMessage());
        return [];
    }
}


/**
 * The receipt's printed date, if it's usable for a schedule lookup: a real
 * Y-m-d no later than tomorrow (time zones) and no older than a year.
 */
function receiptMatchDate(?string $date): ?string
{
    if ($date === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return null;
    }
    $ts = strtotime($date);
    if ($ts === false || $ts > strtotime('+1 day') || $ts < strtotime('-365 days')) {
        return null;
    }
    return $date;
}

/**
 * Score one scheduled stop against a receipt. Pure apart from haversineDistance().
 *
 * Purchase-anchored (the receipt printed a time): bought during the visit window
 * +30, the visit starts later that day within 3h +10 (the next one also gets +20 in
 * nextStopAfterPurchase), visit ended within the hour before +5. Date-only: +10 for
 * the same day. Upload-anchored (no receipt date): the original ±1h/±3h of arrival
 * on today's stops, plus the in-progress boost.
 *
 * @return array{score: int, reasons: string[], start: ?int, crew: bool}
 */
function scoreStopForReceipt(array $stop, string $stopDate, int $userId, ?float $lat, ?float $lng, ?int $anchor, bool $anchorIsPurchase, bool $dateKnown): array
{
    $score = 0;
    $reasons = [];

    if ($lat !== null && $lng !== null && !empty($stop['latitude']) && !empty($stop['longitude'])) {
        $distance = haversineDistance($lat, $lng, (float)$stop['latitude'], (float)$stop['longitude']);
        if ($distance <= 0.2) {
            $score += 50; $reasons[] = 'GPS within 200m';
        } elseif ($distance <= 1.0) {
            $score += 30; $reasons[] = 'GPS within 1km';
        } elseif ($distance <= 5.0) {
            $score += 10; $reasons[] = 'GPS within 5km';
        }
    }

    $crewIds = $stop['crew_ids'] ?? [];
    $crew = in_array($userId, $crewIds) || ($stop['crew_id'] ?? 0) == $userId;
    if ($crew) {
        $score += 20; $reasons[] = 'Crew assigned';
    }

    // Visit window: the stop's estimate, else the first visit's scheduled slot.
    $first = $stop['visits'][0] ?? [];
    $startStr = $stop['estimated_arrival'] ?: ($first['scheduled_time_start'] ?? null);
    $endStr   = $stop['estimated_departure'] ?: ($first['scheduled_time_end'] ?? null);
    $start = $startStr ? strtotime($stopDate . ' ' . $startStr) : false;
    $start = $start === false ? null : $start;
    $end = $endStr ? strtotime($stopDate . ' ' . $endStr) : false;
    if (($end === false || $end === null) && $start !== null) {
        $end = $start + 60 * (int)($first['estimated_duration'] ?? 60 ?: 60);
    }

    if ($anchorIsPurchase && $anchor !== null) {
        $score += 10; $reasons[] = 'Same day as receipt';
        if ($start !== null) {
            if ($anchor >= $start - 900 && $anchor <= $end) {
                $score += 30; $reasons[] = 'Bought during this visit';
            } elseif ($start > $anchor && $start - $anchor <= 3 * 3600) {
                $score += 10; $reasons[] = 'Visit within 3h after purchase';
            } elseif ($anchor > $end && $anchor - $end <= 3600) {
                $score += 5; $reasons[] = 'Bought just after this visit';
            }
        }
    } elseif ($dateKnown) {
        $score += 10; $reasons[] = 'Same day as receipt';
    } elseif ($anchor !== null && $start !== null && $stopDate === date('Y-m-d')) {
        $timeDiff = abs($anchor - $start);
        if ($timeDiff <= 3600) {
            $score += 20; $reasons[] = 'Within 1hr of arrival';
        } elseif ($timeDiff <= 10800) {
            $score += 10; $reasons[] = 'Within 3hr of arrival';
        }
        if (($stop['status'] ?? $stop['stop_status'] ?? '') === 'in_progress') {
            $score += 15; $reasons[] = 'Stop in progress';
        }
    }

    return ['score' => $score, 'reasons' => $reasons, 'start' => $start, 'crew' => $crew];
}

/**
 * Index of the first stop starting after the purchase (within 3h), preferring the
 * purchaser's own crew. Rows carry '_start' / '_crew' from scoreStopForReceipt().
 */
function nextStopAfterPurchase(array $rows, int $purchaseTs): ?int
{
    $best = null;
    foreach ([true, false] as $ownCrewOnly) {
        foreach ($rows as $i => $r) {
            if ($ownCrewOnly && empty($r['_crew'])) continue;
            $start = $r['_start'] ?? null;
            if ($start === null || $start <= $purchaseTs || $start - $purchaseTs > 3 * 3600) continue;
            if ($best === null || $start < $rows[$best]['_start']) $best = $i;
        }
        if ($best !== null) return $best;
    }
    return null;
}


// ═══════════════════════════════════════════════════════════════════════
// Learned store locations (migration 1124)
// ═══════════════════════════════════════════════════════════════════════

/** Learned spots within this distance are the same store. */
const STORE_MATCH_METERS = 150;
/** A receipt this close to a known store is assumed to be from it. */
const STORE_SUGGEST_METERS = 300;
/** A spot shared by this many different vendors is home/office/truck, not a store. */
const NON_STORE_VENDOR_COUNT = 3;

function vendorLocationsLearnedReady(PDO $db): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = $db->query("SHOW COLUMNS FROM vendor_locations LIKE 'receipts_seen'")->rowCount() > 0;
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** Metres between two points. */
function metersBetween(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    return haversineDistance($lat1, $lng1, $lat2, $lng2) * 1000;
}

/**
 * Distinct vendors among located receipts within $meters of a point. Pure.
 * @param array $rows each ['vendor' => id|string, 'lat' => float, 'lng' => float]
 */
function distinctVendorsNear(array $rows, float $lat, float $lng, float $meters): int
{
    $seen = [];
    foreach ($rows as $r) {
        if (metersBetween($lat, $lng, (float)$r['lat'], (float)$r['lng']) <= $meters) {
            $seen[(string)$r['vendor']] = true;
        }
    }
    return count($seen);
}

/**
 * Is this where the crew photographs receipts rather than where they buy — home,
 * the office, the truck's usual spot? On live data a quarter of located receipts
 * shared one spot, and three spots each carried 4+ different vendors.
 */
function isNonStoreSpot(PDO $db, float $lat, float $lng): bool
{
    $dLat = 0.0015;                                   // ~165 m
    $dLng = 0.0015 / max(0.2, cos(deg2rad($lat)));
    $stmt = $db->prepare("
        SELECT COALESCE(CAST(vendor_id AS CHAR), LOWER(vendor_name_raw)) AS vendor, receipt_lat AS lat, receipt_lng AS lng
        FROM expenses
        WHERE receipt_lat BETWEEN ? AND ? AND receipt_lng BETWEEN ? AND ?
    ");
    $stmt->execute([$lat - $dLat, $lat + $dLat, $lng - $dLng, $lng + $dLng]);
    $rows = array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), fn($r) => $r['vendor'] !== null && $r['vendor'] !== '');
    return distinctVendorsNear($rows, $lat, $lng, STORE_MATCH_METERS) >= NON_STORE_VENDOR_COUNT;
}

/**
 * Nearest store this receipt could be from: a hand-entered location, or a learned
 * one confirmed by 2+ receipts. Never at a non-store spot.
 *
 * @return array|null vendor row fields + location + 'meters'
 */
function nearestKnownStore(PDO $db, float $lat, float $lng, float $maxMeters = STORE_SUGGEST_METERS): ?array
{
    try {
        $learned = vendorLocationsLearnedReady($db);
        $dLat = 0.004;                                   // ~450 m box, refined below
        $dLng = 0.004 / max(0.2, cos(deg2rad($lat)));
        $stmt = $db->prepare("
            SELECT vl.vendor_id, vl.lat, vl.lng, " . ($learned ? "vl.source, vl.receipts_seen" : "NULL AS source, 0 AS receipts_seen") . ",
                   v.name AS vendor_name, v.default_accounting_category, v.default_gbp_category, v.gst_exempt, v.pst_exempt
            FROM vendor_locations vl
            JOIN vendors v ON v.id = vl.vendor_id AND v.is_active = 1
            WHERE vl.lat BETWEEN ? AND ? AND vl.lng BETWEEN ? AND ?
        ");
        $stmt->execute([$lat - $dLat, $lat + $dLat, $lng - $dLng, $lng + $dLng]);

        $best = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['source'] === 'learned' && (int)$row['receipts_seen'] < 2) continue;
            $m = metersBetween($lat, $lng, (float)$row['lat'], (float)$row['lng']);
            if ($m <= $maxMeters && ($best === null || $m < $best['meters'])) {
                $best = $row + ['meters' => (int)round($m)];
            }
        }
        if ($best && isNonStoreSpot($db, $lat, $lng)) {
            return null;
        }
        if ($best) {
            $best['receipts_seen'] = (int)$best['receipts_seen'];
        }
        return $best;
    } catch (Throwable $e) {
        error_log('nearestKnownStore: ' . $e->getMessage());
        return null;
    }
}

/** Running centroid after adding one point to a spot seen $n times. Pure. */
function movedCentroid(float $lat, float $lng, int $n, float $newLat, float $newLng): array
{
    $n = max(1, $n);
    return [round(($lat * $n + $newLat) / ($n + 1), 7), round(($lng * $n + $newLng) / ($n + 1), 7)];
}

/**
 * Attach an approved receipt's capture location to its vendor's store spots.
 * Returns what happened: 'skipped' | 'non_store' | 'confirmed' | 'new'.
 */
function learnStoreLocation(PDO $db, int $vendorId, float $lat, float $lng): string
{
    if (!vendorLocationsLearnedReady($db)) {
        return 'skipped';
    }
    if (isNonStoreSpot($db, $lat, $lng)) {
        return 'non_store';
    }
    $stmt = $db->prepare("SELECT id, lat, lng, source, receipts_seen FROM vendor_locations WHERE vendor_id = ? AND lat IS NOT NULL AND lng IS NOT NULL");
    $stmt->execute([$vendorId]);
    $nearest = null;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $loc) {
        $m = metersBetween($lat, $lng, (float)$loc['lat'], (float)$loc['lng']);
        if ($m <= STORE_MATCH_METERS && ($nearest === null || $m < $nearest['m'])) {
            $nearest = $loc + ['m' => $m];
        }
    }

    if ($nearest) {
        if ($nearest['source'] === 'learned') {
            [$cLat, $cLng] = movedCentroid((float)$nearest['lat'], (float)$nearest['lng'], (int)$nearest['receipts_seen'], $lat, $lng);
            $db->prepare("UPDATE vendor_locations SET lat = ?, lng = ?, receipts_seen = receipts_seen + 1, last_seen_at = NOW() WHERE id = ?")
               ->execute([$cLat, $cLng, $nearest['id']]);
        } else {
            // Hand-entered coordinates stay put; just count the confirmation.
            $db->prepare("UPDATE vendor_locations SET receipts_seen = receipts_seen + 1, last_seen_at = NOW() WHERE id = ?")
               ->execute([$nearest['id']]);
        }
        return 'confirmed';
    }

    $db->prepare("
        INSERT INTO vendor_locations (vendor_id, label, lat, lng, source, receipts_seen, last_seen_at)
        VALUES (?, 'Learned from receipts', ?, ?, 'learned', 1, NOW())
    ")->execute([$vendorId, round($lat, 7), round($lng, 7)]);
    return 'new';
}


// ═══════════════════════════════════════════════════════════════════════
// Vendor Accuracy Routing
// ═══════════════════════════════════════════════════════════════════════

/**
 * Look up a vendor's parsing accuracy from vendor_parse_profiles.
 *
 * @param int $vendorId
 * @param PDO $db
 * @return array|null ['accuracy_rate' => float, 'total_receipts' => int] or null
 */
function getVendorAccuracyRouting(int $vendorId, PDO $db): ?array
{
    try {
        $stmt = $db->prepare("
            SELECT accuracy_rate, total_receipts
            FROM vendor_parse_profiles
            WHERE vendor_id = ?
        ");
        $stmt->execute([$vendorId]);
        $profile = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$profile) return null;

        return [
            'accuracy_rate'  => (float)($profile['accuracy_rate'] ?? 0),
            'total_receipts' => (int)($profile['total_receipts'] ?? 0),
        ];
    } catch (\Throwable $e) {
        return null;
    }
}


// ═══════════════════════════════════════════════════════════════════════
// Vendor Auto-Creation Gating (Fuzzy Match)
// ═══════════════════════════════════════════════════════════════════════

/**
 * Check if a vendor hint should auto-create a new vendor or if it matches
 * an existing one via fuzzy matching. Prevents OCR typos from polluting
 * the vendor table.
 *
 * @param string   $vendorHint OCR-extracted vendor name
 * @param PDO      $db
 * @param int      $minConfidence Minimum OCR confidence to allow auto-creation (0-100)
 * @return array ['action' => 'match'|'create'|'skip', 'vendor' => array|null, 'similarity' => float]
 */
function gateVendorAutoCreation(string $vendorHint, PDO $db, int $minConfidence = 70): array
{
    $vendorHint = trim($vendorHint);
    if (empty($vendorHint)) {
        return ['action' => 'skip', 'vendor' => null, 'similarity' => 0];
    }
    // Receipt boilerplate or a cut-off name ("TRANSACTION RECORD", "CITY OF") never makes or picks a vendor: "needs a vendor".
    if (!class_exists('VendorIdentity')) require_once dirname(__DIR__, 2) . '/Modules/Knowledge/Services/VendorIdentity.php';
    if (!VendorIdentity::plausibleName($vendorHint)) {
        // Unless it is exactly an existing vendor's name (a real business called "Bill"): then it is that vendor.
        try {
            $ex = $db->prepare("SELECT id, name, aliases FROM vendors WHERE is_active = 1 AND LOWER(name) = ? LIMIT 1");
            $ex->execute([strtolower($vendorHint)]);
            $row = $ex->fetch(PDO::FETCH_ASSOC);
            if ($row) return ['action' => 'match', 'vendor' => $row, 'similarity' => 100.0, 'reason' => 'Exact vendor name'];
        } catch (\Throwable $e) {
            // fall through to skip
        }
        return ['action' => 'skip', 'vendor' => null, 'similarity' => 0, 'reason' => 'Not a usable vendor name'];
    }

    $hintLower = strtolower($vendorHint);

    try {
        $stmt = $db->query("SELECT id, name, aliases FROM vendors WHERE is_active = 1");
        $vendors = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return ['action' => 'skip', 'vendor' => null, 'similarity' => 0];
    }

    $bestMatch = null;
    $bestSimilarity = 0;

    foreach ($vendors as $vendor) {
        // Check vendor name similarity
        $nameLower = strtolower($vendor['name']);
        $similarity = 0;

        // Exact containment
        if (strpos($hintLower, $nameLower) !== false || strpos($nameLower, $hintLower) !== false) {
            $similarity = 90;
        } else {
            // Levenshtein distance (normalized)
            $maxLen = max(strlen($hintLower), strlen($nameLower));
            if ($maxLen > 0) {
                $distance = levenshtein($hintLower, $nameLower);
                $similarity = (1 - ($distance / $maxLen)) * 100;
            }
        }

        if ($similarity > $bestSimilarity) {
            $bestSimilarity = $similarity;
            $bestMatch = $vendor;
        }

        // Also check aliases
        if (!empty($vendor['aliases'])) {
            $aliases = array_map('trim', explode(',', $vendor['aliases']));
            if (!class_exists('VendorIdentity')) require_once dirname(__DIR__, 2) . '/Modules/Knowledge/Services/VendorIdentity.php';
            foreach ($aliases as $alias) {
                if (empty($alias) || !VendorIdentity::usableAlias($alias)) continue;
                $aliasLower = strtolower($alias);

                $aliasSim = 0;
                if (strpos($hintLower, $aliasLower) !== false || strpos($aliasLower, $hintLower) !== false) {
                    $aliasSim = 85;
                } else {
                    $maxLen = max(strlen($hintLower), strlen($aliasLower));
                    if ($maxLen > 0) {
                        $distance = levenshtein($hintLower, $aliasLower);
                        $aliasSim = (1 - ($distance / $maxLen)) * 100;
                    }
                }

                if ($aliasSim > $bestSimilarity) {
                    $bestSimilarity = $aliasSim;
                    $bestMatch = $vendor;
                }
            }
        }
    }

    // Decision logic:
    // >70% similarity: use existing vendor (likely OCR variant of known vendor)
    // 50-70%: flag for review (might be a match, might not)
    // <50%: allow auto-create (genuinely new vendor)
    if ($bestSimilarity >= 70 && $bestMatch) {
        return [
            'action'     => 'match',
            'vendor'     => $bestMatch,
            'similarity' => round($bestSimilarity, 1),
            'reason'     => sprintf('Fuzzy match to "%s" (%.0f%% similar)', $bestMatch['name'], $bestSimilarity),
        ];
    }

    if ($bestSimilarity >= 50 && $bestMatch) {
        return [
            'action'     => 'review',
            'vendor'     => $bestMatch,
            'similarity' => round($bestSimilarity, 1),
            'reason'     => sprintf('Possible match to "%s" (%.0f%% similar) — needs review', $bestMatch['name'], $bestSimilarity),
        ];
    }

    return [
        'action'     => 'create',
        'vendor'     => null,
        'similarity' => round($bestSimilarity, 1),
        'reason'     => 'No close vendor match found — safe to auto-create',
    ];
}


// ═══════════════════════════════════════════════════════════════════════
// Job-Type Expense Validation
// ═══════════════════════════════════════════════════════════════════════

/**
 * Mapping of job service types to expected expense categories.
 */
const JOB_CATEGORY_MAP = [
    'lawn mowing'          => ['Fuel', 'Materials', 'Repairs/Maintenance'],
    'lawn care'            => ['Fuel', 'Materials', 'Repairs/Maintenance'],
    'hedge trimming'       => ['Fuel', 'Tools/Equipment', 'Disposal/Dump'],
    'tree service'         => ['Fuel', 'Tools/Equipment', 'Disposal/Dump', 'Materials'],
    'landscape install'    => ['Materials', 'Tools/Equipment', 'Disposal/Dump', 'Fuel'],
    'hardscaping'          => ['Materials', 'Tools/Equipment', 'Fuel'],
    'garden maintenance'   => ['Materials', 'Fuel', 'Disposal/Dump'],
    'irrigation'           => ['Materials', 'Tools/Equipment'],
    'snow removal'         => ['Fuel', 'Materials', 'Vehicle'],
    'spring cleanup'       => ['Disposal/Dump', 'Fuel', 'Materials'],
    'fall cleanup'         => ['Disposal/Dump', 'Fuel', 'Materials'],
    'fertilization'        => ['Materials', 'Fuel'],
    'aeration'             => ['Fuel', 'Tools/Equipment'],
    'power washing'        => ['Fuel', 'Tools/Equipment'],
];

/**
 * Validate whether an expense category makes sense for a job's service type.
 *
 * @param int    $jobPlanId Job plan ID
 * @param string $category  Expense accounting category
 * @param PDO|null $db
 * @return array|null ['mismatch' => true, 'message' => string, 'expected' => array] or null if OK
 */
function validateExpenseForJob(int $jobPlanId, string $category, ?PDO $db = null): ?array
{
    if ($db === null) $db = getDB();
    if (empty($category)) return null;

    try {
        // Get the service types for this job's plan line items
        $stmt = $db->prepare("
            SELECT DISTINCT pli.service_type
            FROM plan_line_items pli
            WHERE pli.plan_id = ?
              AND pli.service_type IS NOT NULL
              AND pli.service_type != ''
        ");
        $stmt->execute([$jobPlanId]);
        $serviceTypes = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($serviceTypes)) return null;

        // Collect all expected categories for this job's service types
        $expectedCategories = [];
        foreach ($serviceTypes as $st) {
            $stLower = strtolower($st);
            foreach (JOB_CATEGORY_MAP as $jobType => $cats) {
                if (strpos($stLower, $jobType) !== false || strpos($jobType, $stLower) !== false) {
                    $expectedCategories = array_merge($expectedCategories, $cats);
                }
            }
        }

        $expectedCategories = array_unique($expectedCategories);

        // If we couldn't determine expected categories, don't flag
        if (empty($expectedCategories)) return null;

        // Check if the expense category matches any expected category
        $catLower = strtolower($category);
        foreach ($expectedCategories as $expected) {
            if (strtolower($expected) === $catLower) {
                return null; // Match found — no mismatch
            }
        }

        // Meals and Office/Admin are always acceptable
        if (in_array($category, ['Meals', 'Office/Admin'])) return null;

        return [
            'mismatch' => true,
            'category' => $category,
            'expected' => $expectedCategories,
            'service_types' => $serviceTypes,
            'message'  => sprintf(
                '"%s" is unusual for a %s job (expected: %s)',
                $category,
                implode('/', $serviceTypes),
                implode(', ', $expectedCategories)
            ),
        ];
    } catch (\Throwable $e) {
        error_log('validateExpenseForJob: ' . $e->getMessage());
        return null;
    }
}
