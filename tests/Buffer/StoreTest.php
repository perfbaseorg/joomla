<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Buffer;

use Perfbase\Plugin\System\Perfbase\Buffer\FileBuffer;
use PHPUnit\Framework\Attributes\DataProvider;

class StoreTest extends BufferTestCase
{
    #[DataProvider('stores')]
    public function test_a_finished_trace_is_stored_and_not_sent(string $mode): void
    {
        $this->params['sending_mode'] = $mode;
        $this->request('firstCall');

        self::assertSame([], $this->sdkHttp->bodies);
        self::assertSame([], $this->extension->calls);

        $traces = $this->waiting();
        self::assertCount(1, $traces);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $traces[0]['id']
        );
        self::assertSame(1, $traces[0]['w']);
        self::assertSame('0.0.0', $traces[0]['v']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $traces[0]['t']);

        $data = json_decode($traces[0]['payload'], true);
        self::assertSame(['firstCall'], $data['calls']);
        self::assertSame('0', $data['attributes']['feature_flags']);
        self::assertSame('GET /orders', $data['attributes']['action']);
    }

    #[DataProvider('modes')]
    public function test_the_second_trace_of_a_process_holds_nothing_of_the_first(string $mode): void
    {
        $this->params['sending_mode'] = $mode;
        $this->request('firstCall', '/first');
        $this->request('secondCall', '/second');

        $second = $mode === 'sync'
            ? $this->sdkHttp->bodies[1]
            : $this->waiting()[1]['payload'];

        self::assertStringContainsString('secondCall', $second);
        self::assertStringNotContainsString('first', $second);
        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->extension->attributes);
    }

    #[DataProvider('modes')]
    public function test_made_up_personal_data_is_in_no_stored_trace_and_no_log(string $mode): void
    {
        $this->params['sending_mode'] = $mode;

        $this->request('call', '/reset?email=markerA1@example.test&token=tok_markerB2abc');

        $stored = $mode === 'sync' ? $this->sdkHttp->bodies[0] : $this->waiting()[0]['payload'];
        self::assertStringContainsString('REDACTED', $stored);
        foreach ([$stored, $this->logged()] as $text) {
            self::assertStringNotContainsString('markerA1', $text);
            self::assertStringNotContainsString('markerB2', $text);
        }
    }

    public function test_sync_sends_as_before_and_needs_neither_database_nor_cache(): void
    {
        $this->params['sending_mode'] = 'sync';
        $this->cache->down = true;
        $this->db->setQuery('DROP TABLE #__perfbase_traces')->execute();

        $this->request('firstCall');

        self::assertCount(1, $this->sdkHttp->bodies);
        self::assertSame('', $this->logged());
    }

    public function test_settings_saved_before_sending_existed_keep_working(): void
    {
        unset($this->params['sending_mode'], $this->params['buffer_path']);

        $this->request('firstCall');

        self::assertSame('sync', $this->buffering()->configuredMode());
        self::assertNull($this->buffering()->buffer());
        self::assertCount(1, $this->sdkHttp->bodies);
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__perfbase_traces')->loadResult());
        self::assertSame('', $this->logged());
    }

    public function test_an_unknown_mode_is_reported_once_and_sends_at_once(): void
    {
        $this->params['sending_mode'] = 'carrier-pigeon';

        $this->request('first');
        $this->request('second');

        self::assertCount(2, $this->sdkHttp->bodies);
        self::assertCount(1, $this->logs);
        self::assertStringContainsString('unknown sending mode', $this->logs[0]);
    }

    public function test_debug_mode_surfaces_an_unknown_mode(): void
    {
        $this->params['sending_mode'] = 'carrier-pigeon';
        $this->params['debug'] = '1';

        $this->expectExceptionMessage('unknown sending mode');
        $this->request('first');
    }

    /** @return array<string, array{string, string}> */
    public static function refusedFolders(): array
    {
        return [
            'none given' => ['', 'needs a folder'],
            'relative' => ['traces', 'full path'],
            'inside the web folder' => ['{tmp}/web/traces', 'inside the web folder'],
            'the web folder itself' => ['{tmp}/web', 'inside the web folder'],
            'back into the web folder' => ['{tmp}/other/../web/traces', 'cannot be checked'],
            'link into the web folder' => ['{tmp}/link/traces', 'inside the web folder'],
            'broken link' => ['{tmp}/broken', 'cannot be checked'],
            'open to others' => ['{tmp}/open', '0700'],
        ];
    }

    #[DataProvider('refusedFolders')]
    public function test_a_folder_that_will_not_do_is_refused_and_traces_go_at_once(string $path, string $reason): void
    {
        symlink($this->directory . '/web', $this->directory . '/link');
        symlink($this->directory . '/nowhere', $this->directory . '/broken');
        mkdir($this->directory . '/open');
        chmod($this->directory . '/open', 0755);
        $this->params['sending_mode'] = 'file';
        $this->params['buffer_path'] = str_replace('{tmp}', $this->directory, $path);

        $this->request('first');
        $this->request('second');

        self::assertCount(2, $this->sdkHttp->bodies);
        self::assertCount(1, $this->logs);
        self::assertStringContainsString($reason, $this->logs[0]);
        self::assertSame([], glob($this->directory . '/web/*'));
        [$worked, $message] = $this->buffering()->send();
        self::assertFalse($worked);
        self::assertStringContainsString($reason, $message);
    }

    public function test_a_folder_beside_the_web_folder_is_accepted(): void
    {
        self::assertNull(FileBuffer::problem($this->directory . '/web-traces/deeper', [$this->directory . '/web']));
    }

    public function test_files_and_folder_are_for_their_owner_only(): void
    {
        $this->params['sending_mode'] = 'file';
        $mask = umask(0);
        $this->request('one');
        umask($mask);

        clearstatcache();
        $files = glob($this->directory . '/buffer/*.trace');
        self::assertCount(1, $files);
        self::assertSame(0700, fileperms($this->directory . '/buffer') & 0777);
        self::assertSame(0600, fileperms($files[0]) & 0777);
        self::assertSame([], glob($this->directory . '/buffer/*.tmp'));
    }

    public function test_storage_that_fails_neither_breaks_the_page_nor_logs_the_trace(): void
    {
        $this->db->setQuery('DROP TABLE #__perfbase_traces')->execute();

        $this->request('markerC3Call');

        self::assertCount(1, $this->logs);
        self::assertStringContainsString('trace could not be stored', $this->logs[0]);
        self::assertStringNotContainsString('markerC3', $this->logged());
        self::assertStringNotContainsString(substr(base64_encode('{"calls":["markerC3Call"'), 0, 20), $this->logged());
        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->sdkHttp->bodies);
    }

    public function test_no_database_at_all_sends_at_once(): void
    {
        $services = ['database' => static function (): void {
            throw new \RuntimeException('markerD4 refused');
        }];

        self::assertFalse($this->buffering($services)->keep($this->perfbase));
        self::assertStringNotContainsString('markerD4', $this->logged());
    }

    #[DataProvider('stores')]
    public function test_a_full_buffer_drops_the_trace_and_logs_once(string $mode): void
    {
        $this->params['sending_mode'] = $mode;
        $this->params['buffer_max_megabytes'] = '0.00001';

        $this->request('one');
        $this->request('two');

        self::assertSame(0, $this->buffer()->count());
        self::assertCount(1, $this->logs);
        self::assertStringContainsString('full', $this->logs[0]);
    }

    public function test_the_size_is_not_added_up_for_every_trace(): void
    {
        $this->request('one');
        $this->db->setQuery('UPDATE #__perfbase_traces SET size = 900000000')->execute();
        $this->request('two');

        // The cached total is used, so the large row is not seen yet.
        self::assertSame(2, $this->buffer()->count());
    }

    #[DataProvider('stores')]
    public function test_a_cache_that_is_down_does_not_matter(string $mode): void
    {
        $this->params['sending_mode'] = $mode;
        $this->cache->down = true;

        $this->request('one');
        self::assertSame(1, $this->buffer()->count());

        $this->params['buffer_max_megabytes'] = '0.00001';
        $this->request('two');
        self::assertSame(1, $this->buffer()->count());
    }

    public function test_a_write_that_stops_short_leaves_no_part_of_a_trace(): void
    {
        $this->params['sending_mode'] = 'file';
        mkdir($this->directory . '/buffer', 0700);
        // Nothing can be written into a folder that is read-only.
        chmod($this->directory . '/buffer', 0500);
        if (@file_put_contents($this->directory . '/buffer/probe', 'x') !== false) {
            self::markTestSkipped('The tests run as a user that may write anywhere.');
        }

        $this->request('one');

        chmod($this->directory . '/buffer', 0700);
        self::assertSame(0, $this->buffer()->count());
        self::assertStringContainsString('could not be stored', $this->logged());
    }

    /** Set PERFBASE_TEST_TINY_DIR to a folder on a very small file system. */
    public function test_a_real_full_disk(): void
    {
        $tiny = getenv('PERFBASE_TEST_TINY_DIR');
        if (!$tiny) {
            self::markTestSkipped('No small file system given.');
        }

        $this->params['sending_mode'] = 'file';
        $this->params['buffer_path'] = $tiny . '/buffer';
        for ($i = 0; $i < 40; $i++) {
            $this->request(str_repeat('x', 10000));
        }

        $stored = $this->buffer()->count();
        self::assertGreaterThan(0, $stored);
        self::assertLessThan(40, $stored);
        self::assertSame([], glob($tiny . '/buffer/*.tmp'));
        self::assertCount($stored, $this->waiting());
        self::assertStringContainsString('could not be stored', $this->logged());
        $this->buffer()->clear();
    }

    /**
     * In a transaction of the application a failed statement must cost the
     * trace only. On PostgreSQL it would otherwise take the transaction along.
     */
    #[DataProvider('databases')]
    public function test_a_failed_insert_leaves_the_transaction_of_the_application_alone(string $backend): void
    {
        $this->useDatabase($backend);
        $this->db->setQuery('DROP TABLE IF EXISTS #__perfbase_app')->execute();
        $this->db->setQuery('CREATE TABLE #__perfbase_app (id integer)')->execute();
        // The size is cached, so the INSERT is the statement that fails.
        $this->request('one');
        $this->db->setQuery('DROP TABLE #__perfbase_traces')->execute();

        $this->db->transactionStart();
        $this->db->setQuery('INSERT INTO #__perfbase_app VALUES (1)')->execute();
        $this->request('two');
        $this->db->setQuery('INSERT INTO #__perfbase_app VALUES (2)')->execute();
        $this->db->transactionCommit();

        self::assertSame(2, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__perfbase_app')->loadResult());
        self::assertStringContainsString('could not be stored', $this->logged());

        // Also when the statement that fails is the one that adds up the size.
        $this->cache->entries = [];
        $this->db->transactionStart();
        $this->db->setQuery('INSERT INTO #__perfbase_app VALUES (3)')->execute();
        $this->request('three');
        $this->db->setQuery('INSERT INTO #__perfbase_app VALUES (4)')->execute();
        $this->db->transactionCommit();

        self::assertSame(4, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__perfbase_app')->loadResult());
        $this->db->setQuery('DROP TABLE #__perfbase_app')->execute();
    }

    #[DataProvider('databases')]
    public function test_a_trace_is_stored_inside_an_open_transaction(string $backend): void
    {
        $this->useDatabase($backend);

        $this->db->transactionStart();
        $this->request('one');
        $this->db->transactionCommit();

        self::assertSame(['one'], json_decode($this->waiting()[0]['payload'], true)['calls']);
        self::assertSame('', $this->logged());
    }

    /** @return array<string, array{string}> */
    public static function databases(): array
    {
        return array_diff_key(self::backends(), ['file' => 0]);
    }
}
