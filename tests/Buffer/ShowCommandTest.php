<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Buffer;

use Perfbase\Plugin\System\Perfbase\Console\ShowCommand;
use Perfbase\Plugin\System\Perfbase\Support\TraceText;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class ShowCommandTest extends BufferTestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['__perfbase_test_no_decoder']);
        parent::tearDown();
    }

    /** @return array{int, string} Exit code and output */
    private function show(): array
    {
        $output = new BufferedOutput();
        $code = (new ShowCommand($this->buffering()))->execute(new ArrayInput([]), $output);

        return [$code, $output->fetch()];
    }

    #[DataProvider('backends')]
    public function test_the_newest_waiting_trace_is_printed_and_stays(string $backend): void
    {
        $this->useBackend($backend);
        self::assertSame([0, "No trace is waiting.\n"], $this->show());

        $this->request('older call');
        usleep(2000);
        $this->request('newer call');

        [$code, $output] = $this->show();

        self::assertSame(0, $code);
        self::assertStringContainsString('newer call', $output);
        self::assertStringNotContainsString('older call', $output);
        self::assertSame(2, $this->buffer()->count());
        self::assertCount(2, $this->waiting(), 'Neither claimed nor damaged');
        self::assertSame([], $this->sdkHttp->bodies, 'Nothing is sent');
    }

    public function test_nothing_waits_when_traces_are_sent_at_once(): void
    {
        $this->params['sending_mode'] = 'sync';

        [$code, $output] = $this->show();

        self::assertSame(1, $code);
        self::assertStringContainsString('"Sending mode"', $output);
    }

    public function test_an_extension_that_cannot_decode_is_named(): void
    {
        $GLOBALS['__perfbase_test_no_decoder'] = true;
        $this->request('call');

        [$code, $output] = $this->show();

        self::assertSame(1, $code);
        self::assertStringContainsString('Update it', $output);
    }

    public function test_a_damaged_trace_is_named(): void
    {
        $this->buffer()->store('not a trace', '1.0.0', 1);

        self::assertSame([1, "The trace is damaged.\n"], $this->show());
    }

    public function test_a_database_that_is_not_there_is_logged_and_printed(): void
    {
        $this->db->setQuery('DROP TABLE #__perfbase_traces')->execute();

        [$code, $output] = $this->show();

        self::assertSame(1, $code);
        self::assertStringContainsString('could not be read', $output);
        self::assertStringContainsString('could not be read', $this->logged());
    }

    public function test_a_trace_of_the_installed_extension_reads_as_text(): void
    {
        if (!extension_loaded('perfbase') || !function_exists('perfbase_decode')) {
            self::markTestSkipped('Needs an extension that can decode');
        }

        perfbase_enable('real', 0);
        usleep(2000);
        perfbase_disable('real');
        $trace = perfbase_decode((string) perfbase_get_data());
        perfbase_reset();
        self::assertIsArray($trace);

        $text = '';
        foreach (TraceText::lines($trace) as $line) {
            $text .= $line . "\n";
        }
        self::assertStringContainsString('calls of "real":', $text);
        self::assertStringContainsString('usleep', $text);
    }

    public function test_a_trace_reads_as_text(): void
    {
        $lines = [];
        foreach (TraceText::lines([
            'formatVersion' => 2,
            'attributes' => ['action' => "GET /\e[31mx", 'empty' => ''],
            'exceptions' => ['count' => 1, 'samples' => [['class' => 'A', 'handled' => false, 'line' => null]]],
            'histogram' => ['timeMs' => [0, 25]],
            'processes' => [],
            'spans' => ['http' => [
                ['name' => 'main', 'depth' => 0],
                [
                    'name' => 'PDO::query', 'depth' => 1, 'callCount' => 2, 'totalWallTime' => 1500,
                    'details' => ['query' => 'SELECT <info>?</info>'],
                    'numbers' => ['rows' => ['count' => 2, 'sum' => 7]],
                    'callSite' => ['file' => '/app/a.php', 'line' => 3],
                ],
            ]],
        ]) as $line) {
            $lines[] = $line;
        }

        self::assertSame([
            'formatVersion: 2',
            'attributes:',
            '  action: GET / [31mx',
            '  empty: ',
            'exceptions:',
            '  count: 1',
            '  samples:',
            '    0:',
            '      class: A',
            '      handled: no',
            '      line: none',
            'histogram:',
            '  timeMs: 0, 25',
            'processes:',
            '',
            'calls of "http":',
            '  main',
            '    PDO::query  2 x  1.500 ms',
            '        file: /app/a.php',
            '        line: 3',
            '        query: SELECT <info>?</info>',
            '        rows:',
            '          count: 2',
            '          sum: 7',
        ], $lines);
    }
}
