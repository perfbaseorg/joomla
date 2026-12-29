<?php

namespace Perfbase\Plugin\System\Perfbase\Buffer;

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\Database\DatabaseInterface;
use Joomla\Http\Http;
use Perfbase\Plugin\System\Perfbase\Config\ConfigResolver;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\SDK\Perfbase;

/**
 * The sending modes "database" and "file": which store is used, how a finished
 * trace gets into it and how it is sent. Everything Joomla provides can be
 * replaced, which the tests do.
 */
class Buffering
{
    /** Once per process, and once an hour where the cache works. */
    private static bool $problemReported = false;

    /** @var array<string, mixed> */
    private array $config;

    /** @var callable(string): void */
    private $log;

    /** @var array<string, mixed> */
    private array $services;

    /**
     * @param array<string, mixed> $config The resolved plugin settings
     * @param callable(string): void $log Writes one line, if logging is on
     * @param array<string, mixed> $services Any of: database (callable returning a
     *        DatabaseInterface), cache (object), extension (ExtensionInterface),
     *        http (callable), webFolders (list), ingest (array)
     */
    public function __construct(array $config, callable $log, array $services = [])
    {
        $this->config = $config;
        $this->log = $log;
        $this->services = $services;
    }

    /** Writes one line to the plugin's log, if logging is on. */
    public function log(string $message): void
    {
        ($this->log)($message);
    }

    /** The mode in the settings, `sync` when there is none. */
    public function configuredMode(): string
    {
        $mode = (string) ($this->config['sending_mode'] ?? '');

        return $mode === '' ? 'sync' : $mode;
    }

    /** Why traces are sent at once although the settings ask for something else. */
    public function problem(): ?string
    {
        $mode = $this->configuredMode();

        if ($mode === 'file') {
            $problem = FileBuffer::problem((string) ($this->config['buffer_path'] ?? ''), $this->webFolders());

            return $problem === null ? null : $problem . '. Traces are sent at once until then.';
        }

        if ($mode !== 'sync' && $mode !== 'database') {
            return 'unknown sending mode, using sync. Use sync, database or file.';
        }

        return null;
    }

    /** The store of the mode in use, or null when traces are sent at once. */
    public function buffer(): ?TraceBuffer
    {
        if ($this->configuredMode() === 'sync' || $this->problem() !== null) {
            return null;
        }

        $maxMegabytes = (float) ($this->config['buffer_max_megabytes'] ?? 100);

        if ($this->configuredMode() === 'file') {
            return new FileBuffer((string) $this->config['buffer_path'], $maxMegabytes, $this->cache(), $this->log);
        }

        /** @var callable(): DatabaseInterface $database */
        $database = $this->services['database'] ?? static fn () => Factory::getContainer()->get(DatabaseInterface::class);

        return new DatabaseBuffer($database(), $maxMegabytes, $this->cache(), $this->log);
    }

    /**
     * Take the finished trace from the extension into the buffer. A trace that
     * cannot be stored is lost, and the application goes on.
     *
     * @return bool False when the trace is to be sent at once
     */
    public function keep(Perfbase $perfbase): bool
    {
        $problem = $this->problem();

        if ($problem !== null) {
            $this->reportOnce($problem);

            return false;
        }

        try {
            $buffer = $this->buffer();
        } catch (\Throwable $e) {
            // No database: the trace goes the way it always went.
            $this->failed($e, sprintf('the trace buffer cannot be used (%s).', BufferException::describe($e)));
            return false;
        }

        if ($buffer === null) {
            return false;
        }

        $extension = $this->services['extension'] ?? new PerfbaseExtension();
        assert($extension instanceof ExtensionInterface);

        try {
            // As submitTrace() does, so that both ways record the same.
            $perfbase->setAttribute('feature_flags', (string) $extension->getFlags());
            $payload = $perfbase->getTraceData();
            $version = $extension->getVersion();
            $wireVersion = $extension->getWireVersion();
        } finally {
            $perfbase->reset();
        }

        if ($payload === '' || $version === '' || $wireVersion <= 0) {
            throw new \RuntimeException('Extension returned no usable trace');
        }

        try {
            $buffer->store($payload, $version, $wireVersion);
        } catch (\Throwable $e) {
            // A database error can quote the whole trace: of those, the class only.
            $this->failed($e, sprintf('a trace could not be stored (%s).', BufferException::describe($e)));
        }

        return true;
    }

    /**
     * @return array{bool, string} Whether it worked, and one line that says what happened
     */
    public function send(): array
    {
        $unusable = $this->unusable();

        if ($unusable !== null) {
            return $unusable;
        }

        try {
            $ingest = $this->services['ingest'] ?? $this->ingest();
        } catch (\Throwable $e) {
            $message = 'cannot send, check the API key, API URL, proxy and timeout of the plugin.';
            ($this->log)($message);

            return [false, $message];
        }

        $buffer = $this->buffer();
        assert($buffer !== null);
        $hours = (float) ($this->config['buffer_max_age_hours'] ?? 24);

        return (new Sender($buffer, $ingest, $this->http(), $this->log))->send((int) ($hours * 3600));
    }

    /**
     * What a command or task answers when there is no buffer to work on.
     *
     * @return array{bool, string}|null
     */
    public function unusable(): ?array
    {
        $problem = $this->problem();

        if ($problem !== null) {
            return [false, $problem];
        }

        if ($this->configuredMode() === 'sync') {
            return [true, 'Traces are sent at once (sending mode "sync"), nothing is buffered.'];
        }

        return null;
    }

    /**
     * The same checks of address and key as for sending at once.
     *
     * @return array{url: string, key: string, timeout: int, proxy: string}
     */
    private function ingest(): array
    {
        $sdk = (new ConfigResolver())->buildSdkConfig($this->config);

        return [
            'url' => $sdk->getApiUrl(),
            'key' => (string) $sdk->getApiKey(),
            'timeout' => $sdk->getTimeout(),
            'proxy' => (string) $sdk->getProxy(),
        ];
    }

    private function reportOnce(string $problem): void
    {
        if (self::$problemReported) {
            return;
        }

        self::$problemReported = true;

        try {
            $cache = $this->cache();
            $last = $cache !== null && method_exists($cache, 'get') ? $cache->get('problem') : false;

            if (is_int($last) && time() - $last < 3600) {
                return;
            }

            if ($cache !== null && method_exists($cache, 'store')) {
                $cache->store(time(), 'problem');
            }
        } catch (\Throwable $e) {
            // Without a cache it is reported once per process.
        }

        $this->failed(new \RuntimeException('Perfbase: ' . $problem), $problem);
    }

    /** With debug on, a failure is passed on; else it is one line in the log. */
    private function failed(\Throwable $e, string $message): void
    {
        if (!empty($this->config['debug'])) {
            throw $e;
        }

        ($this->log)($message);
    }

    /** @return array<int, string> */
    private function webFolders(): array
    {
        if (isset($this->services['webFolders'])) {
            return $this->services['webFolders'];
        }

        // JPATH_PUBLIC is Joomla 5's optional separate public folder.
        return array_values(array_map('strval', array_filter([
            defined('JPATH_ROOT') ? constant('JPATH_ROOT') : null,
            defined('JPATH_PUBLIC') ? constant('JPATH_PUBLIC') : null,
        ])));
    }

    private function cache(): ?object
    {
        if (array_key_exists('cache', $this->services)) {
            return $this->services['cache'];
        }

        try {
            return Factory::getContainer()->get(CacheControllerFactoryInterface::class)->createCacheController(
                'output',
                // On even when the site's page cache is off. The lifetime is in minutes.
                ['defaultgroup' => 'plg_system_perfbase', 'caching' => true, 'lifetime' => 60]
            );
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return callable(array<string, mixed>): Http */
    private function http(): callable
    {
        return $this->services['http'] ?? static fn (array $options): Http => HttpFactory::getHttp($options, ['curl']);
    }
}
