<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Buffer;

use Perfbase\Plugin\System\Perfbase\Tests\Helpers\Backends;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * perfbase:sync in real processes against a real HTTP server.
 */
class ProcessTest extends BufferTestCase
{
    #[DataProvider('backends')]
    public function test_two_runs_at_once_never_send_a_trace_twice(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedMany(1500);
        $this->startIngest();
        $this->answer('delay', '100');
        // One server process, so it takes one request at a time; the runs still overlap.
        $gate = $this->directory . '/go';
        $first = $this->startSync($backend, 'key-one', $gate);
        $second = $this->startSync($backend, 'key-two', $gate);
        $this->waitFor(static function () use ($gate): bool {
            return count(glob($gate . '-*') ?: []) === 2;
        });
        touch($gate);

        self::assertSame(0, $this->finish($first), $this->processOutput('key-one'));
        self::assertSame(0, $this->finish($second), $this->processOutput('key-two'));

        $ids = [];
        $senders = [];
        foreach ($this->requests() as $request) {
            $senders[$request['authorization']] = true;
            foreach ($request['traces'] as $trace) {
                $ids[] = $trace['header']['id'];
            }
        }
        self::assertCount(2, $senders, 'Both runs must have sent something.');
        self::assertCount(1500, $ids);
        self::assertCount(1500, array_unique($ids));
        self::assertSame(0, $this->buffer()->count());
    }

    #[DataProvider('backends')]
    public function test_a_run_killed_while_sending_loses_nothing(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedMany(150);
        $this->startIngest();
        $this->answer('delay', '30000');

        $victim = $this->startSync($backend, 'key-one');
        $this->waitFor(function (): bool {
            return $this->requests() !== [];
        });
        proc_terminate($victim, 9);
        $this->finish($victim);

        self::assertSame(150, $this->buffer()->count());

        // A fresh server, as the old one is still waiting.
        proc_terminate($this->processes[0], 9);
        $this->startIngest();
        unlink($this->ingest . '/delay');

        // The claim of the dead run still holds: only the other 50 are free.
        self::assertSame(0, $this->finish($this->startSync($backend, 'key-two')), $this->processOutput('key-two'));
        self::assertSame(100, $this->buffer()->count());

        if ($backend === 'file') {
            foreach (glob($this->directory . '/buffer/*.claim-*') ?: [] as $file) {
                rename($file, preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
            }
        } else {
            $this->db->setQuery('UPDATE #__perfbase_traces SET claimed_until = ' . (time() - 1))->execute();
        }

        self::assertSame(0, $this->finish($this->startSync($backend, 'key-three')), $this->processOutput('key-three'));
        self::assertSame(0, $this->buffer()->count());
    }

    /** A process of its own, so that only sending is measured. */
    #[DataProvider('backends')]
    public function test_sending_a_full_request_holds_each_payload_once(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedMany(100, static function (): string {
            return random_bytes(160 * 1024);
        });
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync($backend, 'key-one')), $this->processOutput('key-one'));

        self::assertCount(100, $this->requests()[0]['traces']);
        self::assertSame(1, preg_match('/peak=(\d+)/', $this->processOutput('key-one'), $match), $this->processOutput('key-one'));
        if (getenv('PERFBASE_TEST_SHOW_PEAK')) {
            fwrite(STDERR, sprintf("\n%s: peak %.1f MB\n", $backend, $match[1] / 1048576));
        }
        // 16 MB of payloads, held once: the body goes to disk as it is built.
        self::assertLessThan(28 * 1048576, (int) $match[1]);
    }

    /** One transaction, as a commit for each row is slow on a busy machine. */
    private function seedMany(int $count, ?callable $payload = null): void
    {
        $file = $this->params['sending_mode'] === 'file';
        $file || $this->db->transactionStart();
        $buffer = $this->buffer();
        for ($i = 0; $i < $count; $i++) {
            $buffer->store($payload === null ? "trace-$i" : $payload(), '1.0.0', 1);
        }
        $file || $this->db->transactionCommit();

        self::assertSame($count, $buffer->count(), $this->logged());
    }

    /** @return resource */
    private function startSync(string $backend, string $apiKey, string $gate = '')
    {
        $worker = [
            'config' => [
                'sending_mode' => $this->params['sending_mode'],
                'buffer_path' => $this->params['buffer_path'],
            ],
            'database' => $backend === 'file' ? null : Backends::options($backend, $this->directory),
            'ingest' => ['url' => "http://127.0.0.1:$this->port", 'key' => $apiKey, 'timeout' => 30, 'proxy' => ''],
        ];

        return $this->processes[] = $this->start(
            [PHP_BINARY, '-d', 'memory_limit=' . (getenv('PERFBASE_TEST_WORKER_MEMORY') ?: '128M'),
                dirname(__DIR__) . '/fixtures/worker.php'],
            ['PERFBASE_WORKER' => (string) json_encode($worker), 'PERFBASE_WORKER_GATE' => $gate],
            $apiKey
        );
    }

    private function processOutput(string $name): string
    {
        return (string) file_get_contents($this->directory . "/$name.log");
    }
}
