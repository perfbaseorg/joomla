<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Helpers;

use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\SubmitResult;

/**
 * Answers each upload with the next scripted result, or throws it.
 */
class ScriptedHttpClient implements HttpClientInterface
{
    /** @var array<int, string> */
    public array $bodies = [];

    /** @var array<int, SubmitResult|\Throwable> */
    private array $outcomes;

    /**
     * @param array<int, SubmitResult|\Throwable> $outcomes
     */
    public function __construct(array $outcomes)
    {
        $this->outcomes = $outcomes;
    }

    public function post(string $uri, array $options = []): SubmitResult
    {
        $this->bodies[] = (string) ($options['body'] ?? '');
        $outcome = array_shift($this->outcomes);

        if ($outcome instanceof \Throwable) {
            throw $outcome;
        }

        return $outcome ?? SubmitResult::success(202);
    }
}
