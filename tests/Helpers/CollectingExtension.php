<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Helpers;

use Perfbase\SDK\Extension\ExtensionInterface;

/**
 * Collects calls and attributes until reset(), like the real extension.
 */
class CollectingExtension implements ExtensionInterface
{
    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $attributes = [];

    public ?string $failingAttribute = null;

    public function isAvailable(): bool
    {
        return true;
    }

    public function startSpan(string $spanName, int $flags, array $attributes = []): void
    {
        $this->attributes = array_merge($this->attributes, $attributes);
    }

    public function stopSpan(string $spanName): void
    {
    }

    public function getSpanData(string $spanName = ''): string
    {
        return (string) json_encode(['calls' => $this->calls, 'attributes' => $this->attributes]);
    }

    public function getVersion(): string
    {
        return '0.0.0';
    }

    public function getWireVersion(): int
    {
        return 1;
    }

    public function getFlags(): int
    {
        return 0;
    }

    public function setAttribute(string $key, string $value): void
    {
        if ($key === $this->failingAttribute) {
            throw new \RuntimeException('Cannot set attribute');
        }

        $this->attributes[$key] = $value;
    }

    public function reset(): void
    {
        $this->calls = [];
        $this->attributes = [];
    }
}
