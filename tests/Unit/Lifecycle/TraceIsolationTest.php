<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Unit\Lifecycle;

use Perfbase\Plugin\System\Perfbase\Lifecycle\AbstractJoomlaProfiler;
use Perfbase\Plugin\System\Perfbase\Tests\Helpers\CollectingExtension;
use Perfbase\Plugin\System\Perfbase\Tests\Helpers\ScriptedHttpClient;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;
use PHPUnit\Framework\TestCase;

/**
 * Real SDK client, with the extension and the HTTP transport faked in memory.
 */
class TraceIsolationTest extends TestCase
{
    private const MARKERS = ['markerA1@example.test', 'tok_markerB2abc'];

    private CollectingExtension $extension;

    private ScriptedHttpClient $http;

    private Perfbase $perfbase;

    public function test_refused_upload_is_not_carried_into_the_next_trace(): void
    {
        $this->useUploads(SubmitResult::retryableFailure(429, 'slow down'), SubmitResult::success(202));

        $this->runJob('first');
        $this->runJob('second');

        $this->assertOnlySecondJob();
    }

    public function test_throwing_upload_is_not_carried_into_the_next_trace(): void
    {
        $this->useUploads(new \RuntimeException('connection lost'), SubmitResult::success(202));

        $this->runJob('first');
        $this->runJob('second');

        $this->assertOnlySecondJob();
    }

    public function test_failing_attribute_leaves_nothing_behind(): void
    {
        $this->useUploads(SubmitResult::success(202));
        $this->extension->failingAttribute = 'job';

        $this->runJob('first');

        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->extension->attributes);
        self::assertSame([], $this->http->bodies);
    }

    public function test_span_that_does_not_stop_leaves_nothing_behind(): void
    {
        $this->useUploads(SubmitResult::success(202));

        $profiler = $this->profiler('first');
        $profiler->startProfiling();
        $this->extension->calls[] = 'first_call';
        $this->perfbase->stopTraceSpan('job');
        $profiler->stopProfiling();

        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->extension->attributes);
        self::assertSame([], $this->http->bodies);
    }

    public function test_failed_upload_is_cleared_in_debug_mode_too(): void
    {
        $this->useUploads(SubmitResult::retryableFailure(429, 'slow down'));

        try {
            $this->runJob('first', ['debug' => true]);
            self::fail('Debug mode should surface the failed upload.');
        } catch (\Perfbase\SDK\Exception\PerfbaseException $e) {
            self::assertSame([], $this->extension->calls);
            self::assertSame([], $this->extension->attributes);
        }
    }

    public function test_exception_messages_never_reach_trace_attributes(): void
    {
        $message = 'Duplicate entry for ' . implode(' ', self::MARKERS);
        $this->useUploads(new \RuntimeException($message), SubmitResult::success(202));

        $this->runJob('first');
        $this->runJob('second');

        self::assertCount(2, $this->http->bodies);

        foreach ($this->http->bodies as $body) {
            foreach (self::MARKERS as $marker) {
                self::assertStringNotContainsString($marker, $body);
            }

            // This adapter records no application exceptions.
            self::assertArrayNotHasKey('exception', json_decode($body, true)['attributes']);
        }
    }

    /**
     * @param SubmitResult|\Throwable ...$outcomes
     */
    private function useUploads(...$outcomes): void
    {
        $config = Config::fromArray(['api_key' => 'test-key']);
        $this->extension = new CollectingExtension();
        $this->http = new ScriptedHttpClient($outcomes);
        $this->perfbase = new Perfbase($config, $this->extension, new ApiClient($config, $this->http));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function runJob(string $name, array $config = []): void
    {
        $profiler = $this->profiler($name, $config);
        $profiler->startProfiling();
        $this->extension->calls[] = $name . '_call';
        $profiler->stopProfiling();
    }

    /**
     * @param array<string, mixed> $config
     */
    private function profiler(string $name, array $config = []): AbstractJoomlaProfiler
    {
        $config += ['sample_rate' => 1.0, 'log_errors' => false];

        return new class ($name, $this->perfbase, $config) extends AbstractJoomlaProfiler {
            /**
             * @param array<string, mixed> $config
             */
            public function __construct(string $name, Perfbase $perfbase, array $config)
            {
                parent::__construct('job', $perfbase, $config);
                $this->setAttributes(['job' => $name, $name . '_only' => 'yes']);
            }

            protected function shouldProfile(): bool
            {
                return true;
            }
        };
    }

    private function assertOnlySecondJob(): void
    {
        self::assertCount(2, $this->http->bodies);

        $second = json_decode($this->http->bodies[1], true);

        self::assertSame(['second_call'], $second['calls']);
        self::assertSame('second', $second['attributes']['job']);
        self::assertArrayNotHasKey('first_only', $second['attributes']);
    }
}
