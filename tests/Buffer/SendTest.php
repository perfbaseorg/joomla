<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Buffer;

use Perfbase\Plugin\System\Perfbase\Console\ClearCommand;
use Perfbase\Plugin\System\Perfbase\Console\SendCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Sending from each backend to a real HTTP server.
 */
class SendTest extends BufferTestCase
{
    #[DataProvider('backends')]
    public function test_the_bytes_arrive_as_stored(string $backend): void
    {
        $this->useBackend($backend);
        $payloads = [random_bytes(10), "\0\n\r" . random_bytes(300000), 'PBB1'];
        foreach ($payloads as $payload) {
            $this->buffer()->store($payload, '1.2.3', 7);
        }
        $this->startIngest();

        self::assertSame([true, 'Sent 3 traces.'], $this->buffering()->send());

        $requests = $this->requests();
        self::assertCount(1, $requests);
        self::assertSame('PBB1', $requests[0]['magic']);
        self::assertSame('POST', $requests[0]['method']);
        self::assertSame('/v1/submit', $requests[0]['path']);
        self::assertSame((string) $requests[0]['bytes'], $requests[0]['length']);
        self::assertSame('Bearer test-key', $requests[0]['authorization']);
        self::assertSame('application/vnd.perfbase.batch', $requests[0]['type']);
        self::assertSame(array_map('sha1', $payloads), array_column($requests[0]['traces'], 'sha1'));
        $header = $requests[0]['traces'][0]['header'];
        self::assertSame(['id', 'w', 'v', 't'], array_keys($header));
        self::assertSame([7, '1.2.3'], [$header['w'], $header['v']]);
        self::assertSame(0, $this->buffer()->count());
    }

    #[DataProvider('backends')]
    public function test_traces_go_oldest_first_in_requests_of_a_hundred(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedTraces(250);
        $this->startIngest();

        self::assertSame([true, 'Sent 250 traces.'], $this->buffering()->send());

        $sizes = array_map(static fn (array $request): int => count($request['traces']), $this->requests());
        self::assertSame([100, 100, 50], $sizes);
        $sent = array_column(array_merge(...array_column($this->requests(), 'traces')), 'start');
        self::assertSame('trace-0', $sent[0]);
        self::assertSame('trace-249', $sent[249]);
        self::assertSame(0, $this->buffer()->count());
    }

    /** The ingest limits the whole body, not the payloads in it. */
    #[DataProvider('backends')]
    public function test_a_request_with_its_framing_stays_within_sixteen_megabytes(string $backend): void
    {
        $this->useBackend($backend);
        // 96 bytes under 16 MB together, so only the framing takes them over.
        $payloads = [];
        for ($i = 0; $i < 16; $i++) {
            $payloads[] = random_bytes(1048570);
            $this->buffer()->store($payloads[$i], '1.0.0', 1);
        }
        $this->startIngest();

        self::assertTrue($this->buffering()->send()[0]);

        $requests = $this->requests();
        self::assertCount(2, $requests);
        $sent = [];
        foreach ($requests as $request) {
            self::assertLessThanOrEqual(16 * 1048576, $request['bytes']);
            $sent = array_merge($sent, array_column($request['traces'], 'sha1'));
        }
        self::assertEqualsCanonicalizing(array_map('sha1', $payloads), $sent);
    }

    #[DataProvider('backends')]
    public function test_a_trace_too_large_for_any_request_does_not_block_the_others(string $backend): void
    {
        $this->useBackend($backend);
        // Fits the limit alone, not with the framing around it.
        $this->buffer()->store(str_repeat('x', 16 * 1048576 - 50), '1.0.0', 1);
        usleep(1100000);
        $this->buffer()->store('second', '1.0.0', 1);
        $this->buffer()->store('third', '1.0.0', 1);
        $this->startIngest();

        self::assertTrue($this->buffering()->send()[0]);

        $requests = $this->requests();
        self::assertCount(2, $requests);
        self::assertEqualsCanonicalizing(['second', 'third'], array_column($requests[1]['traces'], 'start'));
        self::assertSame(0, $this->buffer()->count());
        self::assertMatchesRegularExpression('/refused trace [0-9a-f-]{36} \(413\), it is deleted/', $this->logged());
    }

    #[DataProvider('stores')]
    public function test_each_trace_is_kept_or_deleted_by_its_answer(string $mode): void
    {
        $this->params['sending_mode'] = $mode;
        $this->seedTraces(8);
        $this->startIngest();
        // Null: the answer does not name the trace.
        $this->answer('statuses', (string) json_encode(array_combine(
            ['trace-0', 'trace-1', 'trace-2', 'trace-3', 'trace-4', 'trace-5', 'trace-6', 'trace-7'],
            [202, 400, 413, 415, 422, 429, 503, null]
        )));

        self::assertTrue($this->buffering()->send()[0]);

        self::assertSame(['trace-5', 'trace-6', 'trace-7'], array_column($this->waiting(), 'payload'));
        self::assertCount(4, $this->logs);
        self::assertStringNotContainsString('trace-1', $this->logged());
    }

    /** @return array<string, array{string, int}> */
    public static function outages(): array
    {
        $cases = [];
        foreach (['database', 'file'] as $mode) {
            $statuses = ['ingest away' => 0, 'server error' => 500, 'month full' => 429, 'key refused' => 401,
                'forbidden' => 403, 'redirect' => 307, 'too large' => 413];
            foreach ($statuses as $name => $status) {
                $cases["$mode, $name"] = [$mode, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('outages')]
    public function test_a_request_that_fails_keeps_everything_and_stops(string $mode, int $status): void
    {
        $this->params['sending_mode'] = $mode;
        $this->seedTraces(150);
        if ($status === 0) {
            $this->port = $this->freePort();
        } else {
            $this->startIngest();
            $this->answer('status', (string) $status);
        }

        [$worked, $message] = $this->buffering()->send();

        self::assertFalse($worked);
        self::assertStringContainsString($status === 0 ? 'no answer' : "answered $status", $message);
        self::assertCount($status === 0 ? 0 : 1, $status === 0 ? [] : $this->requests());
        self::assertCount(150, $this->waiting());
        self::assertSame([$message], $this->logs);
        // Neither the answer's text nor a trace is logged.
        self::assertStringNotContainsString('markerH8', $this->logged());
        self::assertStringNotContainsString('trace-', $this->logged());
    }

    public function test_an_answer_that_takes_no_trace_stops_the_run(): void
    {
        $this->seedTraces(150);
        $this->startIngest();
        $this->answer('statuses', (string) json_encode(array_fill_keys(
            array_map(static fn (int $i): string => "trace-$i", range(0, 149)),
            429
        )));

        self::assertFalse($this->buffering()->send()[0]);
        self::assertCount(1, $this->requests());
        self::assertCount(150, $this->waiting());
    }

    public function test_an_answer_without_results_keeps_everything(): void
    {
        $this->seedTraces(2);
        $this->startIngest();
        $this->answer('body', '<html>hello</html>');

        self::assertFalse($this->buffering()->send()[0]);
        self::assertCount(2, $this->waiting());
    }

    #[DataProvider('backends')]
    public function test_old_traces_are_deleted_unsent(string $backend): void
    {
        $this->useBackend($backend);
        $this->params['buffer_max_age_hours'] = '1';
        $this->seedTraces(3);
        $this->startIngest();

        if ($backend === 'file') {
            foreach (array_slice($this->files(), 0, 2) as $file) {
                rename($file, dirname($file) . '/' . (time() - 7200) . '000000' . substr(basename($file), 16));
            }
        } else {
            $old = $this->db->quote(gmdate('Y-m-d\TH:i:s\Z', time() - 7200));
            $first = (int) $this->db->setQuery('SELECT MIN(id) FROM #__perfbase_traces')->loadResult();
            $this->db->setQuery("UPDATE #__perfbase_traces SET created_at = $old WHERE id < " . ($first + 2))->execute();
        }

        self::assertTrue($this->buffering()->send()[0]);

        self::assertSame(['trace-2'], array_column($this->requests()[0]['traces'], 'start'));
        self::assertStringContainsString('deleted 2 traces that were too old', $this->logged());
        self::assertSame(0, $this->buffer()->count());
    }

    public function test_damaged_rows_are_removed_and_the_others_sent(): void
    {
        $this->seedTraces(4);
        $this->db->setQuery("UPDATE #__perfbase_traces SET payload = '!!!' WHERE id = 1")->execute();
        $this->db->setQuery('UPDATE #__perfbase_traces SET size = 999 WHERE id = 2')->execute();
        $this->db->setQuery('UPDATE #__perfbase_traces SET wire_version = 0 WHERE id = 3')->execute();
        $this->startIngest();

        self::assertTrue($this->buffering()->send()[0]);

        self::assertSame(['trace-3'], array_column($this->requests()[0]['traces'], 'start'));
        self::assertStringContainsString('removed 3 damaged', $this->logged());
        self::assertSame(0, $this->buffer()->count());
    }

    public function test_damaged_files_are_removed_and_the_others_sent(): void
    {
        $this->params['sending_mode'] = 'file';
        $this->seedTraces(4);
        $files = $this->files();
        file_put_contents($files[0], '');
        file_put_contents($files[1], "not json\nabc");
        file_put_contents($files[2], substr((string) file_get_contents($files[2]), 0, -2));
        $this->startIngest();

        self::assertTrue($this->buffering()->send()[0]);

        self::assertSame(['trace-3'], array_column($this->requests()[0]['traces'], 'start'));
        self::assertStringContainsString('removed 3 damaged', $this->logged());
        self::assertSame([], $this->files());
    }

    #[DataProvider('stores')]
    public function test_a_trace_with_a_header_the_ingest_cannot_read_is_dropped(string $mode): void
    {
        $this->params['sending_mode'] = $mode;
        $this->seedTraces(2);
        $this->buffer()->store('long', str_repeat('9', 2000), 1);
        $bad = 1;
        if ($mode === 'database') {
            // Not UTF-8, so no JSON can be made of it. A file cannot hold this and still be read.
            $this->buffer()->store('bytes', '1.0.0', 1);
            $this->db->setQuery(
                "UPDATE #__perfbase_traces SET extension_version = CAST(x'312e30ff' AS TEXT) WHERE payload = "
                . $this->db->quote(base64_encode('bytes'))
            )->execute();
            $bad++;
        }
        $this->startIngest();

        self::assertTrue($this->buffering()->send()[0]);

        self::assertSame(['trace-0', 'trace-1'], array_column($this->requests()[0]['traces'], 'start'));
        self::assertSame(0, $this->buffer()->count());
        self::assertStringContainsString("removed $bad damaged traces.", $this->logged());
    }

    #[DataProvider('backends')]
    public function test_the_claim_of_a_dead_run_runs_out(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedTraces(2);
        $this->buffer()->claim('dead');
        $this->startIngest();

        self::assertSame([true, 'Sent 0 traces.'], $this->buffering()->send());
        self::assertSame([], $this->requests());

        $this->expireClaims($backend);

        self::assertSame([true, 'Sent 2 traces.'], $this->buffering()->send());
    }

    public function test_an_address_without_https_is_not_sent_the_key(): void
    {
        $this->seedTraces(1);
        $this->params['api_url'] = 'http://127.0.0.1:1';

        [$worked, $message] = $this->buffering(['ingest' => null])->send();

        self::assertFalse($worked);
        self::assertStringContainsString('check the API key, API URL', $message);
        self::assertSame(1, $this->buffer()->count());
    }

    #[DataProvider('stores')]
    public function test_the_command_answers_with_its_exit_code(string $mode): void
    {
        $this->params['sending_mode'] = $mode;
        $this->startIngest();

        self::assertSame([0, 'Sent 0 traces.'], $this->command('perfbase:sync'));

        $this->seedTraces(2);
        [$code, $output] = $this->command('perfbase:sync', ['--dry-run' => true]);
        self::assertSame(0, $code);
        self::assertStringContainsString('2 traces waiting (', $output);
        self::assertSame([], $this->requests());

        $this->answer('status', '500');
        [$code, $output] = $this->command('perfbase:sync');
        self::assertSame(1, $code);
        self::assertStringContainsString('the ingest answered 500', $output);
    }

    public function test_the_command_says_why_a_folder_of_another_user_cannot_be_read(): void
    {
        $this->params['sending_mode'] = 'file';
        $this->seedTraces(1);
        chmod($this->directory . '/buffer', 0000);

        try {
            if (is_readable($this->directory . '/buffer')) {
                self::markTestSkipped('Permissions do not stop this user.');
            }

            foreach ([[], ['--dry-run' => true]] as $options) {
                [$code, $output] = $this->command('perfbase:sync', $options);
                self::assertSame(1, $code);
                self::assertStringContainsString('send as the user of your website', $output);
            }
        } finally {
            chmod($this->directory . '/buffer', 0700);
        }
    }

    public function test_the_advice_of_a_folder_that_cannot_be_read_reaches_the_operator(): void
    {
        $this->params['sending_mode'] = 'file';
        $this->buffer()->store('secretPayload', '1.0.0', 1);
        chmod($this->directory . '/buffer', 0000);

        try {
            if (is_readable($this->directory . '/buffer')) {
                self::markTestSkipped('Permissions do not stop this user.');
            }

            foreach (
                [['perfbase:sync', []], ['perfbase:sync', ['--dry-run' => true]], ['perfbase:clear', []]] as
                [$name, $options]
            ) {
                $this->logs = [];
                [$code, $output] = $this->command($name, $options);
                self::assertSame(1, $code);

                foreach ([$output, implode('', $this->logs)] as $shown) {
                    self::assertStringContainsString('send as the user of your website', $shown);
                    self::assertStringNotContainsString('secretPayload', $shown);
                }
            }
        } finally {
            chmod($this->directory . '/buffer', 0700);
        }
    }

    public function test_the_command_says_so_when_the_database_is_not_there(): void
    {
        $this->db->setQuery('DROP TABLE #__perfbase_traces')->execute();

        [$code, $output] = $this->command('perfbase:sync');

        self::assertSame(1, $code);
        self::assertStringContainsString('sending failed', $output);
        self::assertSame(1, $this->command('perfbase:sync', ['--dry-run' => true])[0]);
        self::assertSame(1, $this->command('perfbase:clear')[0]);
    }

    public function test_the_commands_have_nothing_to_do_when_sending_at_once(): void
    {
        $this->params['sending_mode'] = 'sync';

        foreach (['perfbase:sync', 'perfbase:clear'] as $name) {
            [$code, $output] = $this->command($name);
            self::assertSame(0, $code);
            self::assertStringContainsString('nothing is buffered', $output);
        }
    }

    #[DataProvider('stores')]
    public function test_clear_asks_unless_forced(string $mode): void
    {
        $this->params['sending_mode'] = $mode;
        $this->seedTraces(3);

        [, $output] = $this->command('perfbase:clear', [], "no\n");
        self::assertStringContainsString('Delete 3 waiting traces unsent?', $output);
        self::assertSame(3, $this->buffer()->count());

        self::assertSame([0, 'Deleted 3 traces.'], $this->command('perfbase:clear', ['--force' => true]));
        self::assertSame(0, $this->buffer()->count());
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    private function command(string $name, array $options = [], ?string $answer = null): array
    {
        $command = $name === 'perfbase:sync'
            ? new SendCommand($this->buffering())
            : new ClearCommand($this->buffering());
        $input = new ArrayInput($options);

        if ($answer !== null) {
            $stream = fopen('php://memory', 'w+');
            fwrite($stream, $answer);
            rewind($stream);
            $input->setStream($stream);
        }
        $output = new BufferedOutput();

        return [$command->execute($input, $output), trim($output->fetch())];
    }

    /** @return array<int, string> */
    private function files(): array
    {
        return glob($this->directory . '/buffer/*.trace*') ?: [];
    }

    protected function expireClaims(string $backend): void
    {
        if ($backend === 'file') {
            foreach ($this->files() as $file) {
                rename($file, preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
            }

            return;
        }

        $this->db->setQuery('UPDATE #__perfbase_traces SET claimed_until = ' . (time() - 1))->execute();
    }
}
