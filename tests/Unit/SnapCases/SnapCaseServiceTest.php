<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Snap recorder: numbers-only validation, idempotent batch store, rate limit, summary with sample sizes, retention. */
class SnapCaseServiceTest extends TestCase
{
    private PDO $db;
    private string $now = '2026-12-02 18:00:00';

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE snap_cases (id INTEGER PRIMARY KEY AUTOINCREMENT, record_id TEXT NOT NULL UNIQUE, business TEXT,
            user_id INT, app_build TEXT, platform TEXT, device_class TEXT, camera_w INT, camera_h INT, analysis_fps REAL,
            find_ms_median INT, analysis_ms_median INT, first_outline_to_shot_ms INT, longest_no_outline_ms INT,
            blk_outline INT, blk_big_edge INT, blk_big_bar INT, blk_small INT, blk_move INT, blk_wait INT, blk_rearm INT, blk_full INT,
            shot_kind TEXT, gate_would_shoot_ms INT, shutter_ms INT, would_have_been_earlier_ms INT, false_fire INT,
            outline_area REAL, outline_whole INT, outline_touch INT, hint_shown TEXT, snapped_within_5s INT, outcome TEXT,
            rd_total TEXT, rd_date TEXT, rd_vendor TEXT, rd_tax TEXT, rd_line_count TEXT, reader_engine TEXT, reader_version TEXT,
            read_ms INT, light_class TEXT, surface_class TEXT, occurred_at TEXT, received_at TEXT)');
    }

    private function ts(): int { return (int)strtotime($this->now . ' UTC'); }

    private function rec(array $over = []): array
    {
        return $over + [
            'record_id' => 'snap-' . bin2hex(random_bytes(6)), 'app_build' => '2.2.21', 'platform' => 'android', 'device_class' => 'tablet',
            'camera_w' => 1280, 'camera_h' => 720, 'analysis_fps' => 5.5, 'find_ms_median' => 40, 'analysis_ms_median' => 90,
            'first_outline_to_shot_ms' => 2400, 'longest_no_outline_ms' => 1500,
            'blk_outline' => 3, 'blk_big_edge' => 1, 'blk_big_bar' => 0, 'blk_small' => 2, 'blk_move' => 4, 'blk_wait' => 5, 'blk_rearm' => 0, 'blk_full' => 0,
            'shot_kind' => 'shadow_would', 'gate_would_shoot_ms' => 2100, 'shutter_ms' => 4200, 'would_have_been_earlier_ms' => 2100,
            'false_fire' => false, 'outline_area' => 0.62, 'outline_whole' => true, 'outline_touch' => false,
            'hint_shown' => 'move_closer', 'snapped_within_5s' => true, 'outcome' => 'kept',
            'rd_total' => 'read_accepted', 'rd_date' => 'edited', 'rd_vendor' => 'empty', 'rd_tax' => 'read_accepted', 'rd_line_count' => 'read_accepted',
            'reader_engine' => 'haiku-5.5', 'reader_version' => '2026.11.28', 'read_ms' => 1800,
            'light_class' => 'normal', 'surface_class' => 'dark', 'occurred_at_ms' => ($this->ts() - 60) * 1000,
        ];
    }

    private function svc(): SnapCaseService { return new SnapCaseService($this->db); }

    private function rows(): int { return (int)$this->db->query('SELECT COUNT(*) FROM snap_cases')->fetchColumn(); }

    public function test_a_full_record_is_clean_and_keeps_its_numbers(): void
    {
        $c = SnapCaseService::clean($this->rec(['record_id' => 'snap-aaaaaaaa']), $this->ts());
        $this->assertTrue($c['ok'], (string)($c['error'] ?? ''));
        $this->assertSame(1280, $c['row']['camera_w']);
        $this->assertSame(0.62, $c['row']['outline_area']);
        $this->assertSame(0, $c['row']['false_fire']);
        $this->assertSame(1, $c['row']['outline_whole']);
        $this->assertSame('2026-12-02 17:59:00', $c['occurred_at']);
    }

    public function test_a_record_with_only_the_required_fields_gets_defaults(): void
    {
        $c = SnapCaseService::clean(['record_id' => 'snap-minimal1', 'platform' => 'ios', 'shot_kind' => 'shutter',
            'occurred_at_ms' => $this->ts() * 1000], $this->ts());
        $this->assertTrue($c['ok']);
        $this->assertSame('unknown', $c['row']['surface_class']);
        $this->assertSame('none', $c['row']['hint_shown']);
        $this->assertSame('unknown', $c['row']['outcome']);
        $this->assertNull($c['row']['gate_would_shoot_ms']);
        $this->assertNull($c['row']['rd_total']);
        $this->assertSame(0, $c['row']['blk_move']);
    }

    public function test_unknown_keys_free_text_and_long_strings_refuse_the_whole_record(): void
    {
        $t = $this->ts();
        $this->assertSame('unknown_key', SnapCaseService::clean($this->rec(['vendor' => 'Acme Lumber']), $t)['error']);
        $this->assertSame('unknown_key', SnapCaseService::clean($this->rec(['note' => 'hello']), $t)['error']);
        $this->assertSame('unknown_key', SnapCaseService::clean($this->rec(['image' => 'AAAA']), $t)['error']);
        $this->assertSame('bad_reader_engine', SnapCaseService::clean($this->rec(['reader_engine' => 'Acme Lumber receipt']), $t)['error'], 'a space is free text');
        $this->assertSame('bad_reader_version', SnapCaseService::clean($this->rec(['reader_version' => str_repeat('a', 41)]), $t)['error']);
        $this->assertTrue(SnapCaseService::clean($this->rec(['reader_version' => str_repeat('a', 40)]), $t)['ok']);
        $this->assertSame('bad_surface_class', SnapCaseService::clean($this->rec(['surface_class' => 'Tim kitchen counter']), $t)['error']);
        $this->assertSame('bad_rd_total', SnapCaseService::clean($this->rec(['rd_total' => '$42.10']), $t)['error']);
        $this->assertSame('bad_app_build', SnapCaseService::clean($this->rec(['app_build' => str_repeat('1', 25)]), $t)['error']);
    }

    public function test_bad_ids_numbers_and_flags_are_refused(): void
    {
        $t = $this->ts();
        $this->assertSame('bad_record_id', SnapCaseService::clean($this->rec(['record_id' => 'x']), $t)['error']);
        $this->assertSame('bad_record_id', SnapCaseService::clean($this->rec(['record_id' => 'has space in it']), $t)['error']);
        $this->assertSame('bad_platform', SnapCaseService::clean($this->rec(['platform' => 'windows']), $t)['error']);
        $this->assertSame('bad_shot_kind', SnapCaseService::clean(array_diff_key($this->rec(), ['shot_kind' => 1]), $t)['error']);
        $this->assertSame('bad_shutter_ms', SnapCaseService::clean($this->rec(['shutter_ms' => -5]), $t)['error']);
        $this->assertSame('bad_shutter_ms', SnapCaseService::clean($this->rec(['shutter_ms' => '4200']), $t)['error'], 'a string is not a number');
        $this->assertSame('bad_shutter_ms', SnapCaseService::clean($this->rec(['shutter_ms' => 99999999]), $t)['error']);
        $this->assertSame('bad_shutter_ms', SnapCaseService::clean($this->rec(['shutter_ms' => 1.5]), $t)['error']);
        $this->assertSame('bad_outline_area', SnapCaseService::clean($this->rec(['outline_area' => 1.5]), $t)['error']);
        $this->assertSame('bad_false_fire', SnapCaseService::clean($this->rec(['false_fire' => 'yes']), $t)['error']);
        $this->assertSame('bad_blk_move', SnapCaseService::clean($this->rec(['blk_move' => 70000]), $t)['error']);
        $this->assertSame('not_an_object', SnapCaseService::clean('text', $t)['error']);
    }

    public function test_negative_earlier_is_allowed_and_nulls_mean_absent(): void
    {
        $c = SnapCaseService::clean($this->rec(['would_have_been_earlier_ms' => -800, 'gate_would_shoot_ms' => null, 'outline_whole' => null]), $this->ts());
        $this->assertTrue($c['ok']);
        $this->assertSame(-800, $c['row']['would_have_been_earlier_ms']);
        $this->assertNull($c['row']['gate_would_shoot_ms']);
        $this->assertNull($c['row']['outline_whole']);
    }

    public function test_the_phone_clock_is_bounded_by_the_server_clock(): void
    {
        $t = $this->ts();
        $this->assertSame('bad_occurred_at', SnapCaseService::clean($this->rec(['occurred_at_ms' => ($t + 2 * 86400) * 1000]), $t)['error']);
        $this->assertSame('bad_occurred_at', SnapCaseService::clean($this->rec(['occurred_at_ms' => ($t - 181 * 86400) * 1000]), $t)['error']);
        $this->assertSame('bad_occurred_at', SnapCaseService::clean(array_diff_key($this->rec(), ['occurred_at_ms' => 1]), $t)['error']);
        $this->assertTrue(SnapCaseService::clean($this->rec(['occurred_at_ms' => ($t - 5 * 86400) * 1000]), $t)['ok'], 'a record queued offline for days is fine');
    }

    public function test_a_batch_stores_each_record_and_a_resend_is_success_not_counted(): void
    {
        $a = $this->rec(); $b = $this->rec();
        $r = $this->svc()->submitBatch('mowology', 7, [$a, $b], $this->now);
        $this->assertTrue($r['ok']);
        $this->assertSame(200, $r['http']);
        $this->assertSame(['stored', 'stored'], array_column($r['results'], 'status'));
        $this->assertSame(2, $this->rows());

        $again = $this->svc()->submitBatch('mowology', 7, [$a, $b], $this->now);
        $this->assertSame(200, $again['http']);
        $this->assertSame(['duplicate', 'duplicate'], array_column($again['results'], 'status'));
        $this->assertSame(2, $this->rows());

        $row = $this->db->query('SELECT * FROM snap_cases ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('mowology', $row['business']);
        $this->assertSame(7, (int)$row['user_id']);
        $this->assertSame($this->now, $row['received_at']);
        $this->assertSame('2026-12-02 17:59:00', $row['occurred_at']);
    }

    public function test_the_same_id_twice_in_one_batch_is_stored_once(): void
    {
        $a = $this->rec();
        $r = $this->svc()->submitBatch('mowology', 7, [$a, $a], $this->now);
        $this->assertSame(['stored', 'duplicate'], array_column($r['results'], 'status'));
        $this->assertSame(1, $this->rows());
    }

    public function test_a_bad_record_is_rejected_alone_and_the_good_ones_are_stored(): void
    {
        $good = $this->rec();
        $r = $this->svc()->submitBatch('mowology', 7, [$this->rec(['note' => 'x']), $good, 'junk'], $this->now);
        $this->assertSame(200, $r['http']);
        $this->assertSame(['rejected', 'stored', 'rejected'], array_column($r['results'], 'status'));
        $this->assertSame('unknown_key', $r['results'][0]['error']);
        $this->assertSame($good['record_id'], $r['results'][1]['record_id']);
        $this->assertSame(1, $this->rows());
    }

    public function test_bad_batches_are_refused(): void
    {
        $this->assertSame('records_required', $this->svc()->submitBatch('m', 1, [], $this->now)['error']);
        $this->assertSame('records_required', $this->svc()->submitBatch('m', 1, 'x', $this->now)['error']);
        $this->assertSame('records_required', $this->svc()->submitBatch('m', 1, ['a' => $this->rec()], $this->now)['error']);
        $big = array_map(function () { return $this->rec(); }, range(1, SnapCaseService::BATCH_MAX + 1));
        $r = $this->svc()->submitBatch('m', 1, $big, $this->now);
        $this->assertSame('too_many_records', $r['error']);
        $this->assertSame(400, $r['http']);
        $this->assertSame(0, $this->rows());
        $ok = array_map(function () { return $this->rec(); }, range(1, SnapCaseService::BATCH_MAX));
        $this->assertSame(200, $this->svc()->submitBatch('m', 1, $ok, $this->now)['http']);
    }

    public function test_rate_limit_is_per_user_per_hour_and_resends_are_free(): void
    {
        $st = $this->db->prepare('INSERT INTO snap_cases (record_id, user_id, platform, shot_kind, occurred_at, received_at) VALUES (?, 7, \'android\', \'auto\', ?, ?)');
        for ($i = 0; $i < SnapCaseService::RATE_PER_HOUR - 1; $i++) $st->execute(['pre-' . str_pad((string)$i, 6, '0', STR_PAD_LEFT), $this->now, '2026-12-02 17:30:00']);
        $dupe = $this->rec(['record_id' => 'pre-000001']);

        $first = $this->rec(); $second = $this->rec(); $third = $this->rec();
        $r = $this->svc()->submitBatch('mowology', 7, [$first, $second, $dupe, $third], $this->now);
        $this->assertSame(429, $r['http']);
        $this->assertSame(['stored', 'rate_limited', 'duplicate', 'rate_limited'], array_column($r['results'], 'status'));

        // Another person is not held back, and the same person is fine an hour later.
        $this->assertSame(200, $this->svc()->submitBatch('mowology', 8, [$this->rec()], $this->now)['http']);
        $this->assertSame(200, $this->svc()->submitBatch('mowology', 7, [$second], '2026-12-02 19:30:01')['http']);
    }

    public function test_summary_gives_rates_with_sample_sizes_by_condition(): void
    {
        $recs = [
            $this->rec(['surface_class' => 'dark', 'first_outline_to_shot_ms' => 2000, 'would_have_been_earlier_ms' => 1000, 'outcome' => 'kept', 'false_fire' => false]),
            $this->rec(['surface_class' => 'dark', 'first_outline_to_shot_ms' => 4000, 'would_have_been_earlier_ms' => -1000, 'outcome' => 'retaken_10s', 'false_fire' => true,
                'rd_total' => 'edited']),
            $this->rec(['surface_class' => 'dark', 'first_outline_to_shot_ms' => 3000, 'gate_would_shoot_ms' => null, 'would_have_been_earlier_ms' => null,
                'outcome' => 'unknown', 'rd_total' => null, 'rd_date' => null]),
            $this->rec(['surface_class' => 'busy', 'shot_kind' => 'auto', 'first_outline_to_shot_ms' => null, 'gate_would_shoot_ms' => null,
                'would_have_been_earlier_ms' => null, 'outcome' => 'filed']),
        ];
        $this->svc()->submitBatch('mowology', 7, $recs, $this->now);
        $s = $this->svc()->summary('surface_class');

        $this->assertSame(['_all', 'dark', 'busy'], array_keys($s), 'pooled row first, then biggest group');
        $d = $s['dark'];
        $this->assertSame(3, $d['n']);
        $this->assertTrue($d['small']);
        $this->assertSame(2, $d['gate_n']);
        $this->assertEqualsWithDelta(2 / 3, $d['gate_rate'], 1e-9);
        $this->assertSame(3, $d['n_to_shot']);
        $this->assertSame(3000.0, $d['median_to_shot_ms']);
        $this->assertSame(2, $d['n_earlier']);
        $this->assertSame(0.0, $d['median_earlier_ms']);
        $this->assertSame(2, $d['n_outcome']);
        $this->assertSame(0.5, $d['retake_rate']);
        $this->assertSame(1, $d['false_fire_n']);
        $this->assertEqualsWithDelta(1 / 3, $d['false_fire_rate'], 1e-9);
        $this->assertSame(2, $d['reader']['total']['n'], 'a snap with no read is not a read');
        $this->assertSame(0.5, $d['reader']['total']['accept_rate']);
        $this->assertSame(2, $d['reader']['date']['n']);
        $this->assertSame(2, $d['reader']['date']['edited']);
        $this->assertSame(0.0, $d['reader']['date']['accept_rate']);

        $this->assertSame(1, $s['busy']['gate_n'], 'an auto shot counts as the gate firing');
        $this->assertNull($s['busy']['median_to_shot_ms']);
        $this->assertSame(0, $s['busy']['n_to_shot']);
        $this->assertSame(4, $s['_all']['n']);
    }

    public function test_summary_period_group_and_empty_table(): void
    {
        $this->assertSame([], $this->svc()->summary('surface_class'));
        $this->svc()->submitBatch('mowology', 7, [$this->rec(['light_class' => 'dim'])], $this->now);
        $this->assertArrayHasKey('dim', $this->svc()->summary('light_class'));
        $this->assertArrayHasKey('dark', $this->svc()->summary('not_a_column'), 'an unknown group falls back, never reaches the SQL');
        $this->assertSame([], $this->svc()->summary('surface_class', '2026-12-03 00:00:00'));
        $o = $this->svc()->overview();
        $this->assertSame(1, $o['total']);
        $this->assertSame($this->now, $o['last_received']);
    }

    public function test_purge_deletes_only_rows_older_than_the_window(): void
    {
        $st = $this->db->prepare('INSERT INTO snap_cases (record_id, platform, shot_kind, occurred_at, received_at) VALUES (?, \'ios\', \'auto\', ?, ?)');
        $st->execute(['old-00000001', '2026-05-01 00:00:00', '2026-05-01 00:00:00']);
        $st->execute(['old-00000002', '2026-06-01 00:00:00', '2026-06-01 00:00:00']);   // 184 days before $now
        $st->execute(['new-00000001', '2026-06-10 00:00:00', '2026-06-10 00:00:00']);   // 175 days before
        $st->execute(['new-00000002', '2026-12-01 00:00:00', '2026-12-01 00:00:00']);
        $this->assertSame(2, $this->svc()->purge($this->now));
        $left = $this->db->query('SELECT record_id FROM snap_cases ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['new-00000001', 'new-00000002'], $left);
        $this->assertSame(0, $this->svc()->purge($this->now));
    }

    public function test_the_table_holds_no_text_column_beyond_labels_and_words(): void
    {
        // The migration is the privacy promise: no TEXT/BLOB column, and every VARCHAR is a short word or label.
        $sql = (string)file_get_contents(__DIR__ . '/../../../database/migrations/1471_snap_cases.sql');
        $this->assertDoesNotMatchRegularExpression('/\b(TEXT|BLOB|JSON)\b/i', preg_replace('/--[^\n]*/', '', $sql));
        preg_match_all('/VARCHAR\((\d+)\)/', $sql, $m);
        $this->assertLessThanOrEqual(64, max(array_map('intval', $m[1])));
        // Every column the service writes is in the migration, and the service accepts no key the table lacks.
        foreach (SnapCaseService::allowedKeys() as $k) {
            if ($k === 'occurred_at_ms') continue;
            $this->assertStringContainsString("  $k ", $sql, $k);
        }
    }

    public function test_the_cron_is_registered_and_its_files_exist(): void
    {
        $this->assertArrayHasKey('snap_cases_retention', BusinessCrons::REGISTRY);
        $c = BusinessCrons::REGISTRY['snap_cases_retention'];
        $this->assertFileExists(__DIR__ . '/../../..' . $c['path']);
        $this->assertFileExists(__DIR__ . '/../../../public/crm/cron/snap_cases_retention.php');
    }
}
