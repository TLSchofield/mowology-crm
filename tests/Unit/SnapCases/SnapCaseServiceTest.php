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
            read_ms INT, light_class TEXT, surface_class TEXT, torch TEXT, torch_by TEXT, device_model TEXT, press_found INT, press_big INT,
            since_prev_ms INT, recorder_overhead_ms INT, occurred_at TEXT, received_at TEXT)');
        $this->db->exec('CREATE TABLE snap_case_update_log (user_id INT NOT NULL, hour_start TEXT NOT NULL, n INT NOT NULL DEFAULT 0, PRIMARY KEY (user_id, hour_start))');
    }

    private function newDb(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ($this->db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $sql) $db->exec($sql);
        return $db;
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

    public function test_new_phone_keys_are_checked(): void
    {
        $t = $this->ts();
        $c = SnapCaseService::clean($this->rec(['torch' => 'on', 'torch_by' => 'person', 'device_model' => 'SM-X110', 'press_found' => true,
            'press_big' => false, 'since_prev_ms' => 600000, 'recorder_overhead_ms' => 5000, 'rd_total' => 'added']), $t);
        $this->assertTrue($c['ok'], (string)($c['error'] ?? ''));
        $this->assertSame('on', $c['row']['torch']);
        $this->assertSame('SM-X110', $c['row']['device_model']);
        $this->assertSame(0, $c['row']['press_big']);
        $none = SnapCaseService::clean(['record_id' => 'snap-minimal2', 'platform' => 'ios', 'shot_kind' => 'shutter', 'occurred_at_ms' => $t * 1000], $t);
        $this->assertNull($none['row']['torch']);
        $this->assertSame('', $none['row']['device_model']);
        foreach ([['torch' => 'flash'], ['torch_by' => 'robot'], ['device_model' => 'Tim iPad'], ['device_model' => str_repeat('a', 25)],
            ['device_model' => ''], ['since_prev_ms' => 600001], ['recorder_overhead_ms' => 5001], ['press_found' => 'yes'], ['rd_date' => 'typed']] as $bad) {
            $key = array_key_first($bad);
            $this->assertSame('bad_' . $key, SnapCaseService::clean($this->rec($bad), $t)['error'], $key);
        }
    }

    public function test_update_fills_only_empty_fields_of_own_row_and_replay_is_harmless(): void
    {
        $base = $this->rec(['outcome' => 'unknown', 'rd_total' => null, 'rd_date' => 'edited', 'read_ms' => null, 'shutter_ms' => null,
            'reader_engine' => '', 'reader_version' => '', 'hint_shown' => 'none', 'snapped_within_5s' => null]);
        $this->svc()->submitBatch('mowology', 7, [$base], $this->now);
        $up = ['update_of' => $base['record_id'], 'outcome' => 'retaken_10s', 'rd_total' => 'added', 'rd_date' => 'empty',
            'read_ms' => 900, 'shutter_ms' => 3100, 'reader_engine' => 'haiku-5.5', 'reader_version' => '1', 'hint_shown' => 'fit_whole', 'snapped_within_5s' => true];
        $r = $this->svc()->submitBatch('mowology', 7, [$up], $this->now);
        $this->assertSame(200, $r['http']);
        $this->assertSame([['record_id' => $base['record_id'], 'status' => 'updated']], $r['results']);
        $row = $this->db->query('SELECT * FROM snap_cases')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('retaken_10s', $row['outcome']);
        $this->assertSame('added', $row['rd_total']);
        $this->assertSame('edited', $row['rd_date'], 'a field already set is never overwritten');
        $this->assertSame(900, (int)$row['read_ms']);
        $this->assertSame(3100, (int)$row['shutter_ms']);
        $this->assertSame('haiku-5.5', $row['reader_engine']);
        $this->assertSame('fit_whole', $row['hint_shown']);
        $this->assertSame(1, (int)$row['snapped_within_5s']);

        $again = $this->svc()->submitBatch('mowology', 7, [$up, ['update_of' => $base['record_id'], 'outcome' => 'kept']], $this->now);
        $this->assertSame(['duplicate', 'duplicate'], array_column($again['results'], 'status'));
        $this->assertSame('retaken_10s', $this->db->query('SELECT outcome FROM snap_cases')->fetchColumn());
        $this->assertSame(1, $this->rows());
    }

    public function test_update_before_its_row_or_for_another_users_row_is_not_found(): void
    {
        $a = $this->rec(['outcome' => 'unknown']);
        $r = $this->svc()->submitBatch('mowology', 7, [['update_of' => $a['record_id'], 'outcome' => 'kept']], $this->now);
        $this->assertSame([['record_id' => $a['record_id'], 'status' => 'rejected', 'error' => 'not_found']], $r['results']);
        $this->assertSame(200, $r['http']);

        $this->svc()->submitBatch('mowology', 7, [$a], $this->now);
        $other = $this->svc()->submitBatch('mowology', 8, [['update_of' => $a['record_id'], 'outcome' => 'kept']], $this->now);
        $this->assertSame('not_found', $other['results'][0]['error']);
        $wrongBusiness = $this->svc()->submitBatch('other', 7, [['update_of' => $a['record_id'], 'outcome' => 'kept']], $this->now);
        $this->assertSame('not_found', $wrongBusiness['results'][0]['error']);
        $this->assertSame('unknown', $this->db->query('SELECT outcome FROM snap_cases')->fetchColumn());

        // The row arrives, the same update now works.
        $ok = $this->svc()->submitBatch('mowology', 7, [['update_of' => $a['record_id'], 'outcome' => 'kept']], $this->now);
        $this->assertSame('updated', $ok['results'][0]['status']);
    }

    public function test_update_in_the_same_batch_after_its_row_works_and_bad_updates_are_rejected(): void
    {
        $a = $this->rec(['outcome' => 'unknown']);
        $r = $this->svc()->submitBatch('mowology', 7, [$a, ['update_of' => $a['record_id'], 'outcome' => 'filed'],
            ['update_of' => $a['record_id'], 'platform' => 'ios'],
            ['update_of' => $a['record_id'], 'note' => 'x'],
            ['update_of' => $a['record_id'], 'outcome' => 'Acme'],
            ['update_of' => 'x'], ['update_of' => 5]], $this->now);
        $this->assertSame(['stored', 'updated', 'rejected', 'rejected', 'rejected', 'rejected', 'rejected'], array_column($r['results'], 'status'));
        $this->assertSame(['unknown_key', 'unknown_key', 'bad_outcome', 'bad_record_id', 'bad_record_id'], array_column(array_slice($r['results'], 2), 'error'));
        $this->assertSame('filed', $this->db->query('SELECT outcome FROM snap_cases')->fetchColumn());
    }

    public function test_updates_have_their_own_hourly_cap_and_do_not_use_the_new_record_quota(): void
    {
        $a = $this->rec(['outcome' => 'unknown']);
        $this->svc()->submitBatch('mowology', 7, [$a], $this->now);
        // New-record quota used up: updates still work, they have their own cap.
        $st = $this->db->prepare('INSERT INTO snap_cases (record_id, user_id, platform, shot_kind, occurred_at, received_at) VALUES (?, 7, \'android\', \'auto\', ?, ?)');
        for ($i = 0; $i < SnapCaseService::RATE_PER_HOUR; $i++) $st->execute(['fill-' . str_pad((string)$i, 6, '0', STR_PAD_LEFT), $this->now, '2026-12-02 17:30:00']);
        $r = $this->svc()->submitBatch('mowology', 7, [['update_of' => $a['record_id'], 'outcome' => 'kept']], $this->now);
        $this->assertSame(200, $r['http']);
        $this->assertSame('updated', $r['results'][0]['status']);
        $this->assertSame(1, (int)$this->db->query('SELECT n FROM snap_case_update_log WHERE user_id = 7')->fetchColumn());

        $many = array_fill(0, SnapCaseService::BATCH_MAX + 1, ['update_of' => $a['record_id'], 'outcome' => 'kept']);
        $this->assertSame('too_many_records', $this->svc()->submitBatch('mowology', 7, $many, $this->now)['error']);
    }

    public function test_update_cap_returns_429_with_the_unprocessed_items_as_rate_limited(): void
    {
        $a = $this->rec(['outcome' => 'unknown']);
        $this->svc()->submitBatch('mowology', 7, [$a], $this->now);
        $this->db->prepare('INSERT INTO snap_case_update_log (user_id, hour_start, n) VALUES (7, ?, ?)')->execute(['2026-12-02 18:00:00', SnapCaseService::UPDATE_RATE_PER_HOUR - 2]);
        $items = [];
        for ($i = 0; $i < 4; $i++) $items[] = ['update_of' => $a['record_id'], 'outcome' => 'kept'];
        $r = $this->svc()->submitBatch('mowology', 7, $items, $this->now);
        $this->assertSame(429, $r['http']);
        $this->assertSame(['updated', 'duplicate', 'rate_limited', 'rate_limited'], array_column($r['results'], 'status'));
        $this->assertSame($a['record_id'], $r['results'][2]['record_id']);
        $this->assertSame(SnapCaseService::UPDATE_RATE_PER_HOUR, (int)$this->db->query('SELECT n FROM snap_case_update_log WHERE user_id = 7')->fetchColumn());
        // A new record in the same batch is not held by the update cap; another user and the next hour are free.
        $mixed = $this->svc()->submitBatch('mowology', 7, [$this->rec(), $items[0]], $this->now);
        $this->assertSame(['stored', 'rate_limited'], array_column($mixed['results'], 'status'));
        $this->assertSame(200, $this->svc()->submitBatch('mowology', 8, [$items[0]], $this->now)['http']);
        $this->assertSame('duplicate', $this->svc()->submitBatch('mowology', 7, [$items[0]], '2026-12-02 19:00:01')['results'][0]['status']);
        // The counter rows older than two days go with the purge.
        $this->db->prepare('INSERT INTO snap_case_update_log (user_id, hour_start, n) VALUES (9, ?, 5)')->execute(['2026-11-29 00:00:00']);
        $this->svc()->purge($this->now);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM snap_case_update_log WHERE user_id = 9')->fetchColumn());
    }

    public function test_pooled_view_merges_each_business_aggregate_and_folds_small_businesses(): void
    {
        $big1 = $this->newDb(); $big2 = $this->newDb(); $tiny = $this->newDb(); $broken = new PDO('sqlite::memory:');
        $broken->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $put = function (PDO $db, int $n, array $over) {
            $svc = new SnapCaseService($db);
            $recs = [];
            for ($i = 0; $i < $n; $i++) $recs[] = $this->rec($over);
            for ($off = 0; $off < $n; $off += 50) $svc->submitBatch('x', 1 + intdiv($off, 50), array_slice($recs, $off, 50), $this->now);
        };
        $put($big1, 6, ['surface_class' => 'dark', 'first_outline_to_shot_ms' => 2000, 'outcome' => 'kept']);
        $put($big2, 6, ['surface_class' => 'dark', 'first_outline_to_shot_ms' => 4000, 'outcome' => 'retaken_10s']);
        $put($tiny, 2, ['surface_class' => 'busy', 'first_outline_to_shot_ms' => 3000, 'outcome' => 'kept']);
        $dbs = ['alpha' => $big1, 'beta' => $big2, 'gamma' => $tiny, 'delta' => $broken, 'empty' => $this->newDb()];
        $p = SnapCaseService::pool(array_keys($dbs), static function (string $k) use ($dbs) { return $dbs[$k]; }, 'surface_class');

        $this->assertSame(3, $p['businesses'], 'the empty business adds nothing');
        $this->assertSame(1, $p['skipped'], 'a business without the table is skipped, not fatal');
        $this->assertSame([['business' => 'alpha', 'n' => 6], ['business' => 'beta', 'n' => 6]], $p['by_business']);
        $this->assertSame(['businesses' => 1, 'n' => null], $p['other'], 'a business under 5 snaps is folded into other, its exact count not shown');
        $this->assertSame(14, $p['stats']['_all']['n']);
        $this->assertSame(3, $p['stats']['_all']['businesses']);
        $this->assertSame(12, $p['stats']['dark']['n']);
        $this->assertSame(2, $p['stats']['dark']['businesses']);
        $this->assertSame(3000.0, $p['stats']['dark']['median_to_shot_ms'], 'median of 6 x 2.0 s and 6 x 4.0 s');
        $this->assertSame(0.5, $p['stats']['dark']['retake_rate']);
        $this->assertSame(1.0, $p['stats']['dark']['blockers']['move']['rate']);
        $this->assertSame(12, $p['stats']['dark']['reader']['total']['n']);
        $this->assertArrayNotHasKey('busy', $p['stats'], 'a condition only one contributor has is left out of the pooled view');
        // The pooled output carries counts only: no user id, no record id, no row.
        $this->assertStringNotContainsString('snap-', json_encode($p));
    }

    public function test_pooled_view_keeps_everything_when_there_is_only_one_contributor_and_merges_small_ones(): void
    {
        $solo = $this->newDb();
        (new SnapCaseService($solo))->submitBatch('x', 1, [$this->rec(['surface_class' => 'busy'])], $this->now);
        $p = SnapCaseService::pool(['only'], static function () use ($solo) { return $solo; });
        $this->assertArrayHasKey('busy', $p['stats']);

        $t1 = $this->newDb(); $t2 = $this->newDb();
        (new SnapCaseService($t1))->submitBatch('x', 1, [$this->rec(['surface_class' => 'busy'])], $this->now);
        (new SnapCaseService($t2))->submitBatch('x', 1, [$this->rec(['surface_class' => 'busy'])], $this->now);
        $dbs = ['a' => $t1, 'b' => $t2];
        $q = SnapCaseService::pool(['a', 'b'], static function ($k) use ($dbs) { return $dbs[$k]; });
        $this->assertSame(['businesses' => 2, 'n' => 2], $q['other']);
        $this->assertArrayHasKey('busy', $q['stats'], 'small businesses together are one contributor; alone there is nothing to compare');
        $this->assertSame(1, $q['stats']['busy']['businesses']);
    }

    public function test_summary_groups_by_shot_kind_and_outcome_and_rounds_times_to_a_tenth_of_a_second(): void
    {
        $this->svc()->submitBatch('mowology', 7, [$this->rec(['shot_kind' => 'auto', 'first_outline_to_shot_ms' => 2440]),
            $this->rec(['shot_kind' => 'shutter', 'first_outline_to_shot_ms' => 2460, 'outcome' => 'retaken_10s'])], $this->now);
        $this->assertArrayHasKey('auto', $this->svc()->summary('shot_kind'));
        $this->assertArrayHasKey('retaken_10s', $this->svc()->summary('outcome'));
        $this->assertSame(2400.0, $this->svc()->summary('shot_kind')['auto']['median_to_shot_ms']);
        $this->assertSame(2500.0, $this->svc()->summary('shot_kind')['shutter']['median_to_shot_ms']);
    }

    public function test_added_counts_as_a_read_in_the_summary(): void
    {
        $this->svc()->submitBatch('mowology', 7, [$this->rec(['rd_total' => 'added']), $this->rec(['rd_total' => 'read_accepted'])], $this->now);
        $t = $this->svc()->summary('surface_class')['_all']['reader']['total'];
        $this->assertSame(2, $t['n']);
        $this->assertSame(1, $t['added']);
        $this->assertSame(0.5, $t['accept_rate']);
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
