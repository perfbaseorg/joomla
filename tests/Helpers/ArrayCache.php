<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Helpers;

/**
 * Stands in for Joomla's output cache controller.
 */
class ArrayCache
{
    /** @var array<string, mixed> */
    public array $entries = [];

    public bool $down = false;

    /** @return mixed */
    public function get(string $id)
    {
        $this->check();

        return $this->entries[$id] ?? false;
    }

    /** @param mixed $data */
    public function store($data, string $id): bool
    {
        $this->check();
        $this->entries[$id] = $data;

        return true;
    }

    private function check(): void
    {
        if ($this->down) {
            throw new \RuntimeException('cache down');
        }
    }
}
