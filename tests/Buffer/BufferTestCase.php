<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Buffer;

use Joomla\Database\DatabaseInterface;
use Perfbase\Plugin\System\Perfbase\Buffer\Buffering;
use Perfbase\Plugin\System\Perfbase\Buffer\TraceBuffer;
use Perfbase\Plugin\System\Perfbase\Config\ConfigResolver;
use Perfbase\Plugin\System\Perfbase\Lifecycle\HttpRequestLifecycle;
use Perfbase\Plugin\System\Perfbase\Tests\Helpers\ArrayCache;
use Perfbase\Plugin\System\Perfbase\Tests\Helpers\Backends;
use Perfbase\Plugin\System\Perfbase\Tests\Helpers\CollectingExtension;
use Perfbase\Plugin\System\Perfbase\Tests\Helpers\ScriptedHttpClient;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use PHPUnit\Framework\TestCase;

abstract class BufferTestCase extends TestCase
{
    protected string $directory;

    protected CollectingExtension $extension;

    /** Where the SDK uploads in mode `sync`. */
    protected ScriptedHttpClient $sdkHttp;

    protected Perfbase $perfbase;

    protected ArrayCache $cache;

    protected DatabaseInterface $db;

    /** @var array<string, mixed> Plugin settings */
    protected array $params;

    /** @var array<int, string> */
    protected array $logs = [];

    private string $errorLog = '';

    /** @var array<int, resource> */
    protected array $processes = [];

    protected string $ingest = '';

    protected int $port = 0;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/perfbase-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/web', 0700, true);

        $this->extension = new CollectingExtension();
        $this->sdkHttp = new ScriptedHttpClient([]);
        $sdkConfig = Config::new('test-key', 0, 'https://ingest.test', null, 5);
        $this->perfbase = new Perfbase($sdkConfig, $this->extension, new ApiClient($sdkConfig, $this->sdkHttp));
        $this->cache = new ArrayCache();
        $this->params = [
            'enabled' => '1',
            'api_key' => 'test-key',
            'api_url' => 'https://ingest.test',
            'sample_rate' => '1',
            'sending_mode' => 'database',
            'buffer_path' => $this->directory . '/buffer',
        ];
        $this->useDatabase('sqlite');

        // The lifecycles write to PHP's error log.
        $this->errorLog = (string) ini_set('error_log', $this->directory . '/php-errors.log');
        (new \ReflectionProperty(Buffering::class, 'problemReported'))->setValue(null, false);
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }

        ini_set('error_log', $this->errorLog);
        self::remove($this->directory);
        $_SERVER['REQUEST_URI'] = '';
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
                self::remove($path . '/' . $name);
            }
            rmdir($path);
        } elseif (is_file($path) || is_link($path)) {
            unlink($path);
        }
    }

    protected function useDatabase(string $backend): void
    {
        $options = Backends::options($backend, $this->directory);

        if ($options === null) {
            $this->markTestSkipped("No $backend server given.");
        }

        $this->db = Backends::driver($options);
        Backends::createTable($this->db);
    }

    /** @param array<string, mixed> $services */
    protected function buffering(array $services = []): Buffering
    {
        return new Buffering(
            (new ConfigResolver())->resolve($this->params),
            function (string $message): void {
                $this->logs[] = $message;
            },
            $services + $this->services()
        );
    }

    /** @return array<string, mixed> */
    protected function services(): array
    {
        return [
            'database' => fn (): DatabaseInterface => $this->db,
            'cache' => $this->cache,
            'extension' => $this->extension,
            'http' => [Backends::class, 'http'],
            'webFolders' => [$this->directory . '/web'],
            'ingest' => ['url' => "http://127.0.0.1:$this->port", 'key' => 'test-key', 'timeout' => 5, 'proxy' => ''],
        ];
    }

    protected function buffer(): TraceBuffer
    {
        $buffer = $this->buffering()->buffer();
        $this->assertNotNull($buffer);

        return $buffer;
    }

    /** One traced page view, as the plugin runs it. */
    protected function request(string $call, string $uri = '/orders'): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $uri;

        $config = (new ConfigResolver())->resolve($this->params);
        $lifecycle = new HttpRequestLifecycle(new class {
            public function isClient(string $name): bool
            {
                return $name === 'site';
            }
        }, $this->perfbase, $config);
        $lifecycle->useBuffering($this->buffering());

        $lifecycle->startProfiling();
        $this->extension->calls[] = $call;
        $lifecycle->stopProfiling();
    }

    /**
     * Everything waiting, oldest first, without keeping it claimed.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function waiting(): array
    {
        $buffer = $this->buffer();
        $traces = [];
        while (($batch = $buffer->claim('looking')) !== null) {
            $traces = array_merge($traces, $batch['traces']);
        }
        $buffer->release('looking');

        return $traces;
    }

    protected function seedTraces(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->buffer()->store("trace-$i", '1.0.0', 1);
        }
        $this->assertSame($count, $this->buffer()->count());
    }

    /** What the plugin wrote to any log. */
    protected function logged(): string
    {
        return implode("\n", $this->logs) . (string) @file_get_contents($this->directory . '/php-errors.log');
    }

    protected function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    protected function startIngest(): void
    {
        $this->ingest = $this->directory . '/ingest';
        if (!is_dir($this->ingest)) {
            mkdir($this->ingest, 0700, true);
        }
        $this->port = $this->freePort();

        $this->processes[0] = $this->start(
            [PHP_BINARY, '-d', 'post_max_size=0', '-d', 'memory_limit=256M', '-S', "127.0.0.1:$this->port",
                dirname(__DIR__) . '/fixtures/ingest.php'],
            ['INGEST_DIR' => $this->ingest],
            'ingest'
        );
        $this->waitFor(function (): bool {
            $socket = @fsockopen('127.0.0.1', $this->port);

            return $socket !== false && fclose($socket);
        });
    }

    /** Steer the ingest, see tests/fixtures/ingest.php. */
    protected function answer(string $what, string $value): void
    {
        file_put_contents($this->ingest . '/' . $what, $value);
    }

    /** @return array<int, array<string, mixed>> */
    protected function requests(): array
    {
        clearstatcache();
        $requests = [];
        foreach (glob($this->ingest . '/request-*.json') ?: [] as $file) {
            $request = json_decode((string) file_get_contents($file), true);
            if (is_array($request)) {
                $requests[] = $request;
            }
        }

        return $requests;
    }

    /**
     * @param array<int, string> $command
     * @param array<string, string> $environment
     * @return resource
     */
    protected function start(array $command, array $environment, string $name)
    {
        $output = ['file', $this->directory . "/$name.log", 'a'];
        $process = proc_open($command, [1 => $output, 2 => $output], $pipes, null, $environment + getenv());
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start a process');
        }

        return $process;
    }

    /** @param resource $process */
    protected function finish($process): int
    {
        $code = -1;
        $this->waitFor(function () use ($process, &$code): bool {
            $status = proc_get_status($process);
            $code = $status['exitcode'];

            return !$status['running'];
        });

        return $code;
    }

    protected function waitFor(callable $condition): void
    {
        $until = microtime(true) + 120;
        while (!$condition()) {
            if (microtime(true) > $until) {
                $logs = '';
                foreach (glob($this->directory . '/*.log') ?: [] as $log) {
                    $logs .= file_get_contents($log);
                }
                $this->fail('Timed out. ' . substr($logs, -2000));
            }
            usleep(20000);
        }
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['database' => ['database'], 'file' => ['file']];
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['sync' => ['sync']] + self::stores();
    }

    /** @return array<string, array{string}> */
    public static function backends(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pdomysql' => ['pdomysql'], 'pgsql' => ['pgsql'],
            'file' => ['file']];
    }

    protected function useBackend(string $backend): void
    {
        if ($backend === 'file') {
            $this->params['sending_mode'] = 'file';
            return;
        }

        $this->useDatabase($backend);
    }
}
