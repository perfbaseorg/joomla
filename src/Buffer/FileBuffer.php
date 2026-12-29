<?php

namespace Perfbase\Plugin\System\Perfbase\Buffer;

/**
 * One file per trace: a JSON header line, then the payload.
 *
 * The name starts with the time in microseconds. A run claims a file by
 * renaming it to `<name>.claim-<until>-<token>`, which only one run can do.
 */
class FileBuffer extends TraceBuffer
{
    private const NAME = '/^((\d{16})-[0-9a-f-]+\.trace)(?:\.claim-(\d+)-(\w+))?$/';

    private string $directory;

    public function __construct(string $directory, float $maxMegabytes, ?object $cache, callable $log)
    {
        parent::__construct($maxMegabytes, $cache, $log);
        $this->directory = rtrim($directory, '/\\');
    }

    /**
     * Why a folder cannot hold traces, or null when it can.
     *
     * @param array<int, string> $webFolders
     */
    public static function problem(string $path, array $webFolders): ?string
    {
        if ($path === '') {
            return 'file sending needs a folder outside the web folder';
        }

        if (preg_match('~^(/|[A-Za-z]:[/\\\\]|\\\\\\\\)~', $path) !== 1) {
            return 'the trace folder must be a full path';
        }

        $resolved = self::resolve($path);

        if ($resolved === null) {
            return 'the trace folder path cannot be checked (a broken link, or ".." after a missing folder)';
        }

        foreach ($webFolders as $folder) {
            $folder = self::resolve($folder);

            if ($folder !== null && stripos($resolved . '/', rtrim($folder, '/') . '/') === 0) {
                return 'the trace folder is inside the web folder, choose one outside it';
            }
        }

        if (DIRECTORY_SEPARATOR === '/' && is_dir($path) && (fileperms($path) & 0077) !== 0) {
            return 'other users can open the trace folder, set its permissions to 0700';
        }

        return null;
    }

    /**
     * The real path of a folder that may not exist yet.
     */
    private static function resolve(string $path): ?string
    {
        $missing = [];

        while (($real = @realpath($path)) === false) {
            $name = basename($path);
            $parent = dirname($path);

            if (@is_link($path) || $name === '..' || $name === '.' || $parent === $path) {
                return null;
            }

            array_unshift($missing, $name);
            $path = $parent;
        }

        return rtrim(str_replace('\\', '/', implode('/', array_merge([rtrim($real, '/\\')], $missing))), '/');
    }

    protected function write(array $header, string $payload): void
    {
        $this->createDirectory();

        $data = json_encode($header + ['s' => strlen($payload)]) . "\n" . $payload;
        $temporary = $this->directory . '/' . $header['id'] . '.tmp';
        $name = number_format(microtime(true), 6, '', '') . '-' . $header['id'] . '.trace';
        // The file is never open to others, not even for a moment.
        $mask = umask(0077);

        try {
            if (@file_put_contents($temporary, $data) !== strlen($data)) {
                throw new BufferException('Short write');
            }
            @chmod($temporary, 0600);
            if (!@rename($temporary, $this->directory . '/' . $name)) {
                throw new BufferException('Cannot rename the trace file');
            }
        } finally {
            umask($mask);
            // Still there only if something above failed.
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public function count(): int
    {
        return count($this->files());
    }

    public function bytes(): int
    {
        $bytes = 0;
        foreach (array_keys($this->files()) as $path) {
            // Another run may have taken it in the meantime.
            $bytes += (int) @filesize($path);
        }

        return $bytes;
    }

    public function newest(): ?string
    {
        $path = array_key_last($this->files());
        // Another run may have taken it in the meantime.
        $content = $path === null ? false : @file_get_contents($path);
        $header = $content === false ? false : strpos($content, "\n");

        return $content === false || $header === false ? null : (string) substr($content, $header + 1);
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $traces = [];
        $damaged = 0;
        $bytes = self::BODY_BYTES;
        $claimed = 0;

        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token || $file['until'] > $now) {
                continue;
            }

            // The file's size, a little more than its payload's.
            $bytes += self::bytesInRequest((int) @filesize($path));
            if ($claimed === self::BATCH_TRACES || ($claimed > 0 && $bytes > self::BATCH_BYTES)) {
                break;
            }

            $mine = $this->directory . '/' . $file['name'] . '.claim-' . ($now + self::CLAIM_SECONDS) . '-' . $token;
            if (!@rename($path, $mine)) {
                continue;
            }
            $claimed++;

            $handle = @fopen($mine, 'rb');
            if ($handle === false) {
                continue; // Unreadable is not damaged: leave it.
            }

            // Read in two parts, so that the payload is in memory once.
            $header = json_decode((string) fgets($handle), true);
            $payload = (string) stream_get_contents($handle);
            fclose($handle);

            if (
                !is_array($header)
                || !is_string($header['id'] ?? null)
                || !is_int($header['w'] ?? null)
                || !is_string($header['v'] ?? null)
                || !is_string($header['t'] ?? null)
                || $payload === ''
                || ($header['s'] ?? null) !== strlen($payload)
                || self::header([
                    'id' => $header['id'],
                    'w' => $header['w'],
                    'v' => $header['v'],
                    't' => $header['t'],
                ]) === null
            ) {
                @unlink($mine);
                $damaged++;
                continue;
            }

            $traces[] = ['key' => $mine, 'payload' => $payload] + $header;
        }

        return $claimed === 0 ? null : ['traces' => $traces, 'damaged' => $damaged];
    }

    public function release(string $token): void
    {
        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token) {
                @rename($path, $this->directory . '/' . $file['name']);
            }
        }
    }

    public function delete(array $keys): void
    {
        foreach ($keys as $path) {
            @unlink((string) $path);
        }
    }

    public function expire(int $before): int
    {
        $expired = 0;
        foreach ($this->files() as $path => $file) {
            if ($file['until'] <= time() && $file['time'] < $before && @unlink($path)) {
                $expired++;
            }
        }

        // Left behind by a process that was killed while writing.
        foreach ($this->temporaryFiles() as $path) {
            if ((int) @filemtime($path) < time() - 3600) {
                @unlink($path);
            }
        }

        return $expired;
    }

    public function clear(): int
    {
        $cleared = 0;
        foreach (array_keys($this->files()) as $path) {
            $cleared += @unlink($path) ? 1 : 0;
        }
        $this->delete($this->temporaryFiles());

        return $cleared;
    }

    /** Servers that share a cache each have their own files, so their own sizes. */
    protected function cacheKey(string $name): string
    {
        return $name . '-' . md5(static::class . gethostname() . $this->directory);
    }

    private function createDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        // Another request may create it at the same moment.
        if (!@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new BufferException('cannot create the trace folder');
        }

        @chmod($this->directory, 0700);
    }

    /**
     * Waiting traces, oldest first, keyed by path.
     *
     * @return array<string, array{name: string, time: int, until: int, token: string}>
     */
    private function files(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }

        $names = @scandir($this->directory);
        if ($names === false) {
            throw new BufferException('cannot read the trace folder, send as the user of your website');
        }

        $files = [];
        foreach ($names as $name) {
            if (preg_match(self::NAME, $name, $match) === 1) {
                $files[$this->directory . '/' . $name] = [
                    'name' => $match[1],
                    'time' => (int) substr($match[2], 0, -6),
                    'until' => (int) ($match[3] ?? 0),
                    'token' => $match[4] ?? '',
                ];
            }
        }

        return $files;
    }

    /** @return array<int, string> */
    private function temporaryFiles(): array
    {
        return glob($this->directory . '/*.tmp') ?: [];
    }
}
