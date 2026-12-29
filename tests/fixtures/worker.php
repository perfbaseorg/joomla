<?php

/*
 * A second process for the tests: runs the perfbase:sync command with the
 * settings in PERFBASE_WORKER (JSON).
 */

require __DIR__ . '/../bootstrap.php';

use Perfbase\Plugin\System\Perfbase\Buffer\Buffering;
use Perfbase\Plugin\System\Perfbase\Console\SendCommand;
use Perfbase\Plugin\System\Perfbase\Tests\Helpers\Backends;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

$worker = json_decode((string) getenv('PERFBASE_WORKER'), true);
$database = $worker['database'] === null ? null : Backends::driver($worker['database']);
$buffering = new Buffering(
    $worker['config'],
    static function (string $message): void {
        echo 'log: ' . $message . "\n";
    },
    [
        'database' => static fn () => $database,
        'cache' => null,
        'webFolders' => [],
        'ingest' => $worker['ingest'],
        'http' => [Backends::class, 'http'],
    ]
);

// Loading the classes takes long enough for one run to finish before the next has begun.
$gate = getenv('PERFBASE_WORKER_GATE');
if ($gate) {
    touch($gate . '-' . getmypid());
    for ($i = 0; $i < 6000 && !file_exists($gate); $i++) {
        usleep(10000);
        clearstatcache();
    }
}

$before = memory_get_usage();
$code = (new SendCommand($buffering))->execute(new ArrayInput([]), new ConsoleOutput());
// What sending needed on top of the loaded classes.
echo 'peak=' . (memory_get_peak_usage() - $before) . "\n";
exit($code);
