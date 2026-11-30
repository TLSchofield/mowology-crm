<?php
declare(strict_types=1);

final class OnboardingApiPresenter
{
    /** Gather canonical service values, then hand them to the pure shape builders below. */
    /** @param list<string>|null $knows  the step keys the phone declared (null = all), so 'ready' matches its map */
    public static function data(PDO $db, int $userId, string $dbName, ?array $knows = null): array
    {
        require_once __DIR__ . '/OnboardingService.php';
        require_once dirname(__DIR__, 2) . '/Settings/Services/BusinessIdentityService.php';
        require_once dirname(__DIR__, 2) . '/Settings/Services/Registry/OrgBookBcProvider.php';
        require_once dirname(__DIR__, 2) . '/QuickBooks/Services/QboConnectionService.php';
        require_once dirname(__DIR__, 2) . '/QuickBooks/Services/QboOnboardingService.php';
        require_once dirname(__DIR__, 2) . '/QuickBooks/Services/QboSyncService.php';
        $ctx = new OnboardingContext($db, $userId);
        $name = new OnboardingNameModule();
        $identity = new BusinessIdentityService($db, new OrgBookBcProvider($dbName), $userId);
        $qmod = new OnboardingQuickBooksModule();
        $conn = null;
        try { $conn = new QboConnectionService($db); } catch (Throwable $e) { $conn = null; }
        $connected = $conn && $conn->tablesReady() && $conn->company() !== null;
        $qbo = new QboOnboardingService($db, $connected ? $conn : null);
        $invited = $ctx->setting('onboarding_accountant_invited');
        try { $logins = (int)$ctx->one("SELECT COUNT(*) FROM users WHERE role = 'accountant'"); } catch (Throwable $e) { $logins = 0; }
        $qf = OnboardingQboFacts::read($ctx);   // what a read QuickBooks already says, or null
        return [
            'name' => self::nameData($name->me($ctx), $name->known($ctx), $name->nextPart($ctx)),
            'company' => self::companyData($identity->current()),
            'quickbooks' => self::quickBooksData($qmod->answer($ctx), (bool)$connected, $qbo->hasSnapshot(), $qbo->partSummaries(), $qbo->canWrite(),
                                                  $qbo->partPreviews(), $connected ? (new QboSyncService($conn))->auto() : ['on' => false, 'from' => null]),
            'contacts' => ['answer' => (new OnboardingContactsModule())->answer($ctx), 'count' => max(0, (int)$ctx->setting('onboarding_contacts_count'))],
            'terms' => ['accepted' => $ctx->setting(OnboardingTermsModule::SETTING) === OnboardingTermsModule::TERMS_VERSION, 'version' => OnboardingTermsModule::TERMS_VERSION,
                        'terms_url' => OnboardingTermsModule::TERMS_URL, 'privacy_url' => OnboardingTermsModule::PRIVACY_URL],
            'gst' => ['qbo' => $qf, 'answer' => (new OnboardingGstModule())->answer($ctx), 'number' => (string)$ctx->one('SELECT gst_registration FROM business_settings WHERE id = 1'), 'filing' => (string)$ctx->setting('gst_filing')],
            'yearend' => ['qbo' => $qf, 'answer' => (new OnboardingYearEndModule())->answer($ctx)],
            'payroll' => ['qbo' => $qf, 'answer' => (new OnboardingPayrollModule())->answer($ctx), 'app' => (string)$ctx->setting('onboarding_payroll_app')],
            'books' => ['acknowledged' => $ctx->setting('onboarding_books_ack') === '1'],
            'accountant' => ['invited_name' => $invited !== null && $invited !== '' ? $invited : null, 'logins' => $logins],
            'counts' => self::counts($db),
            'done' => ['ready' => (new OnboardingService($ctx, null, $knows))->readyToFinish(), 'complete' => $ctx->setting('onboarding_complete') === '1'],
        ];
    }
    /** How many active clients and jobs the business has, made on the web or a phone, so an app can tell a real office account from an empty one. */
    public static function counts(PDO $db): array
    {
        $n = function (string $sql) use ($db): int {
            try { return (int)$db->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; }
        };
        return ['clients' => $n('SELECT COUNT(*) FROM contacts WHERE is_active = 1'), 'jobs' => $n('SELECT COUNT(*) FROM jobs')];
    }
    /** Build the phone map without leaking web-only row fields. */
    public static function present(array $map, ?string $next, bool $readyToFinish, array $data = []): array
    {
        $steps = [];
        foreach ($map as $row) {
            $key = (string)($row['key'] ?? '');
            $steps[] = ['key' => $key, 'title' => (string)($row['title'] ?? ''), 'state' => (string)($row['state'] ?? 'todo'),
                'head' => (string)($row['owner'] ?? ''), 'skippable' => (bool)($row['skippable'] ?? false),
                'data' => $data[$key] ?? []];
        }
        $c = is_array($data['counts'] ?? null) ? $data['counts'] : [];
        return ['ok' => true, 'steps' => $steps, 'next' => $next, 'ready_to_finish' => $readyToFinish,
                'counts' => ['clients' => max(0, (int)($c['clients'] ?? 0)), 'jobs' => max(0, (int)($c['jobs'] ?? 0))]];
    }

    public static function nameData(array $me, array $known, ?string $nextPart): array
    {
        $quiet = !empty($me['quiet_start']) && !empty($me['quiet_end']) ? ['from' => substr((string)$me['quiet_start'], 0, 5), 'to' => substr((string)$me['quiet_end'], 0, 5), 'weekends' => !empty($me['quiet_weekends'])] : null;
        return ['first' => (string)($me['first_name'] ?? ''), 'last' => (string)($me['last_name'] ?? ''), 'preferred' => (string)($me['preferred_name'] ?? ''),
            'mobile' => (string)($me['phone'] ?? ''), 'channel' => (string)($me['contact_channel'] ?? ''), 'quiet' => $quiet,
            'parts' => ['name' => (bool)($known[0] ?? false), 'reach' => (bool)($known[1] ?? false), 'quiet' => (bool)($known[2] ?? false)], 'next_part' => $nextPart];
    }

    public static function companyData(array $current): array
    {
        $i = is_array($current['identity'] ?? null) ? $current['identity'] : [];
        return ['entered_name' => $i['entered_name'] ?? null, 'legal_name' => $i['legal_name'] ?? null, 'operating_name' => $i['operating_name'] ?? null,
            'registration_number' => $i['registration_number'] ?? null, 'status' => $i['registration_status'] ?? null,
            'confirmed' => !empty($i['owner_confirmed_at']) || (($i['source'] ?? '') === 'owner' && !empty($i['legal_name']))];
    }

    /** A row's summary: what accepting did once done, else what it would bring in (from the read). */
    public static function quickBooksData(?string $answer, bool $connected, bool $hasSnapshot, array $summaries, bool $canWrite, array $previews = [], array $auto = []): array
    {
        $labels = ['business' => 'Business', 'clients' => 'Clients', 'services' => 'Services', 'suppliers' => 'Suppliers', 'accounts' => 'Accounts'];
        $parts = [];
        foreach ($labels as $key => $label) {
            $done = array_key_exists($key, $summaries);
            $parts[] = ['key' => $key, 'label' => $label, 'done' => $done, 'summary' => (string)($done ? $summaries[$key] : ($previews[$key] ?? ''))];
        }
        $on = !empty($auto['on']); $from = $on && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($auto['from'] ?? '')) ? (string)$auto['from'] : null;
        return ['answer' => in_array($answer, ['yes', 'no'], true) ? $answer : null, 'connected' => $connected, 'has_snapshot' => $hasSnapshot,
            'parts' => $parts, 'can_write' => $canWrite, 'sending' => [
                'on' => $on, 'from' => $from, 'offer' => $connected && $hasSnapshot && !$on,
                'title' => 'Send new invoices to QuickBooks?',
                'body' => 'From today, make invoices in Ittai, not in QuickBooks. Ittai sends each invoice, its payments and your receipts to QuickBooks for you.',
                'on_label' => 'Yes, from today', 'off_label' => 'Not now',
                'done_line' => $on && $from !== null ? 'Sending to QuickBooks from ' . date('d M Y', strtotime($from)) : null,
            ]];
    }
}
