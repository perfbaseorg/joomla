<?php

namespace Perfbase\Plugin\System\Perfbase\Buffer;

/**
 * Finished traces that wait to be sent in bulk.
 *
 * A trace is an array with `key` (how the store finds it again), `id`, `w`
 * (wire version), `v` (extension version), `t` (created at) and `payload`.
 */
abstract class TraceBuffer
{
    /** A claim that is not finished within this time is free again. */
    public const CLAIM_SECONDS = 120;

    public const BATCH_TRACES = 100;

    /** The ingest's limit on the whole body of a request. */
    public const BATCH_BYTES = 16777216;

    /** `PBB1`, before the first trace. */
    protected const BODY_BYTES = 4;

    /** The ingest refuses the whole request over a longer header. */
    private const HEADER_BYTES = 1024;

    /** Around each payload: two lengths of 4 bytes and the header. */
    private const FRAME_BYTES = self::HEADER_BYTES + 8;

    private const SIZE_SECONDS = 10;

    private const FULL_LOG_SECONDS = 3600;

    private int $maxBytes;

    /** A Joomla cache controller, or anything else with get() and store(). */
    private ?object $cache;

    /** @var callable(string): void */
    private $log;

    /**
     * @param callable(string): void $log
     */
    public function __construct(float $maxMegabytes, ?object $cache, callable $log)
    {
        $this->maxBytes = (int) ($maxMegabytes * 1048576);
        $this->cache = $cache;
        $this->log = $log;
    }

    /**
     * Keep a trace for later. A full buffer drops it.
     *
     * A failure throws. The caller logs no more than BufferException::describe()
     * says, as a database error can quote the whole trace.
     */
    public function store(string $payload, string $extensionVersion, int $wireVersion): void
    {
        $this->isolated(function () use ($payload, $extensionVersion, $wireVersion): void {
            if ($this->cachedBytes() + strlen($payload) > $this->maxBytes) {
                $this->logFull();
                return;
            }

            $this->write([
                'id' => self::uuid(),
                'w' => $wireVersion,
                'v' => $extensionVersion,
                't' => gmdate('Y-m-d\TH:i:s\Z'),
            ], $payload);
        });
    }

    /** Run the storing of a trace so that its failure stays its own. */
    protected function isolated(\Closure $store): void
    {
        $store();
    }

    /**
     * The header of a trace in a request.
     *
     * @param array<string, mixed> $trace With `id`, `w`, `v` and `t`
     *
     * @return string|null Null when the ingest could never read it
     */
    public static function header(array $trace): ?string
    {
        $header = json_encode(['id' => $trace['id'], 'w' => $trace['w'], 'v' => $trace['v'], 't' => $trace['t']]);

        return $header === false || strlen($header) > self::HEADER_BYTES ? null : $header;
    }

    /** What a trace adds to the body of a request, at most. */
    protected static function bytesInRequest(int $payloadBytes): int
    {
        return $payloadBytes + self::FRAME_BYTES;
    }

    /** Add up the size again, so that requests see what was just sent. */
    public function renewCachedBytes(): void
    {
        $this->cacheSet('bytes', $this->bytes());
    }

    private function cachedBytes(): int
    {
        $cached = $this->cacheGet('bytes', self::SIZE_SECONDS);

        if ($cached === null) {
            $cached = $this->bytes();
            $this->cacheSet('bytes', $cached);
        }

        return $cached;
    }

    private function logFull(): void
    {
        if ($this->cacheGet('full', self::FULL_LOG_SECONDS) !== null) {
            return;
        }

        $this->cacheSet('full', 1);
        ($this->log)('the trace buffer is full, new traces are dropped. Is the sending task or command running?');
    }

    /** A cache that is down must not matter. */
    private function cacheGet(string $name, int $maxAge): ?int
    {
        if ($this->cache === null || !method_exists($this->cache, 'get')) {
            return null;
        }

        try {
            $entry = $this->cache->get($this->cacheKey($name));
        } catch (\Throwable $e) {
            return null;
        }

        // Joomla counts cache lifetimes in minutes, so the age is checked here.
        return is_array($entry) && time() - (int) $entry[0] < $maxAge ? (int) $entry[1] : null;
    }

    private function cacheSet(string $name, int $value): void
    {
        if ($this->cache === null || !method_exists($this->cache, 'store')) {
            return;
        }

        try {
            $this->cache->store([time(), $value], $this->cacheKey($name));
        } catch (\Throwable $e) {
            // The cache only saves time.
        }
    }

    protected function cacheKey(string $name): string
    {
        return $name . '-' . md5(static::class);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param array{id: string, w: int, v: string, t: string} $header
     */
    abstract protected function write(array $header, string $payload): void;

    abstract public function count(): int;

    abstract public function bytes(): int;

    /** The payload of the trace that came last, left where it is; null when none waits. */
    abstract public function newest(): ?string;

    /**
     * Claim the oldest free traces for one request. Damaged ones are removed.
     *
     * @return array{traces: array<int, array<string, mixed>>, damaged: int}|null Null when nothing is free
     */
    abstract public function claim(string $token): ?array;

    /** Free again whatever is still claimed with this token. */
    abstract public function release(string $token): void;

    /** @param array<int, int|string> $keys */
    abstract public function delete(array $keys): void;

    /** Delete unclaimed traces older than the given time, return how many. */
    abstract public function expire(int $before): int;

    abstract public function clear(): int;
}
