<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Buffer;

use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Mockery;
use Perfbase\Plugin\System\Perfbase\Extension\PerfbasePlugin;
use Perfbase\Plugin\System\Perfbase\Lifecycle\CliLifecycle;

/**
 * What the plugin hooks into Joomla: the console, the scheduler and the
 * settings screen.
 */
class PluginBufferingTest extends BufferTestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_every_handler_the_plugin_had_is_still_subscribed(): void
    {
        $events = PerfbasePlugin::getSubscribedEvents();

        foreach (['onAfterInitialise', 'onAfterRoute', 'onAfterDispatch', 'onAfterRespond'] as $event) {
            self::assertSame($event, $events[$event]);
        }
        foreach ($events as $method) {
            self::assertTrue(method_exists(PerfbasePlugin::class, $method), $method);
        }
    }

    public function test_a_page_view_is_buffered_by_the_plugin(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/page';
        $plugin = $this->plugin($this->application());

        $plugin->onAfterInitialise();
        $plugin->onAfterRespond();

        self::assertSame([], $this->sdkHttp->bodies);
        self::assertSame(1, $this->buffer()->count());
    }

    public function test_the_console_gets_the_commands(): void
    {
        $application = new class {
            /** @var array<int, string> */
            public array $names = [];

            public function isClient(string $name): bool
            {
                return false;
            }

            public function addCommand(object $command): void
            {
                $this->names[] = $command->getName();
            }
        };

        $this->plugin($application)->onConsoleStart();

        self::assertSame(['perfbase:sync', 'perfbase:clear', 'perfbase:show'], $application->names);
    }

    public function test_the_scheduler_is_offered_the_sending_task(): void
    {
        $subject = new class {
            /** @var array<string, string> */
            public array $options = [];

            /** @param array<string, string> $options */
            public function addOptions(array $options): void
            {
                $this->options += $options;
            }
        };

        $this->plugin($this->application())->onTaskOptionsList(new Event('onTaskOptionsList', ['subject' => $subject]));

        self::assertSame([PerfbasePlugin::TASK => 'PLG_SYSTEM_PERFBASE_TASK_SEND'], $subject->options);
    }

    public function test_the_task_sends_and_is_not_profiled_itself(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/index.php?option=com_ajax&plugin=RunSchedulerWebcron';
        $this->seedTraces(2);
        $this->startIngest();
        $plugin = $this->plugin($this->application());

        // Joomla runs the task in the middle of a request that is being traced.
        $plugin->onAfterInitialise();
        $event = $this->taskEvent(PerfbasePlugin::TASK);
        $plugin->onExecuteTask($event);
        $plugin->onAfterRespond();

        self::assertSame(['status' => 0, 'output' => 'Sent 2 traces.'], $event->result);
        self::assertSame(0, $this->buffer()->count());
        self::assertSame([], $this->sdkHttp->bodies);
    }

    public function test_the_task_reports_a_failure_and_leaves_other_tasks_alone(): void
    {
        $this->seedTraces(1);
        $this->port = $this->freePort();
        $plugin = $this->plugin($this->application());

        $other = $this->taskEvent('plg_task_other.routine');
        $plugin->onExecuteTask($other);
        self::assertSame([], $other->result);

        $event = $this->taskEvent(PerfbasePlugin::TASK);
        $plugin->onExecuteTask($event);
        self::assertSame(5, $event->result['status']);
    }

    public function test_the_commands_of_this_plugin_are_never_profiled(): void
    {
        foreach (['perfbase:sync' => false, 'perfbase:clear' => false, 'cache:clean' => true] as $command => $traced) {
            $_SERVER['argv'] = ['joomla.php', $command];
            $lifecycle = new CliLifecycle(new class {
            }, $this->perfbase, ['enabled' => true, 'sample_rate' => 1.0, 'include' => ['console' => ['*']]]);
            $lifecycle->startProfiling();

            self::assertSame($traced, $lifecycle->isStarted(), $command);
            $lifecycle->stopProfiling();
        }
    }

    public function test_saving_settings_warns_when_buffered_traces_would_not_be_sent(): void
    {
        $this->db->setQuery('CREATE TABLE #__scheduler_tasks (type TEXT, state INTEGER)')->execute();
        $application = $this->application();
        $plugin = $this->plugin($application);
        $save = function (array $params, array $arguments = []) use ($plugin, $application): array {
            $application->messages = [];
            $extension = (object) ['element' => 'perfbase', 'folder' => 'system', 'params' => json_encode($params)];
            $plugin->onExtensionAfterSave(new Event(
                'onExtensionAfterSave',
                $arguments ?: ['context' => 'com_plugins.plugin', 'subject' => $extension]
            ));

            return $application->messages;
        };

        self::assertSame([], $save(['sending_mode' => 'sync']));
        self::assertSame([['PLG_SYSTEM_PERFBASE_NO_TASK', 'warning']], $save(['sending_mode' => 'database']));
        self::assertStringContainsString('needs a folder', $save(['sending_mode' => 'file'])[0][0]);
        // Joomla 4.4 numbers the arguments instead of naming them.
        $extension = (object) ['element' => 'perfbase', 'folder' => 'system', 'params' => '{"sending_mode":"database"}'];
        self::assertCount(1, $save([], ['com_plugins.plugin', $extension, false]));

        $type = $this->db->quote(PerfbasePlugin::TASK);
        $this->db->setQuery("INSERT INTO #__scheduler_tasks VALUES ($type, 1)")->execute();
        self::assertSame([], $save(['sending_mode' => 'database']));
    }

    private function plugin(object $application): PerfbasePlugin
    {
        $resolver = new class ($this->params) extends \Perfbase\Plugin\System\Perfbase\Config\ConfigResolver {
            /** @param array<string, mixed> $fixed */
            public function __construct(private array $fixed)
            {
            }

            public function resolve(array $params = []): array
            {
                return parent::resolve($params ?: $this->fixed);
            }
        };
        $plugin = new PerfbasePlugin(Mockery::mock(DispatcherInterface::class), [], $resolver, $this->perfbase);
        $plugin->setApplication($application);
        $plugin->setServices($this->services());

        return $plugin;
    }

    private function application(): object
    {
        return new class {
            /** @var array<int, array{string, string}> */
            public array $messages = [];

            public function isClient(string $name): bool
            {
                return $name === 'site';
            }

            public function enqueueMessage(string $message, string $type): void
            {
                $this->messages[] = [$message, $type];
            }
        };
    }

    private function taskEvent(string $routine): Event
    {
        return new class ($routine) extends Event {
            /** @var array<string, mixed> */
            public array $result = [];

            public function __construct(private string $routine)
            {
                parent::__construct('onExecuteTask');
            }

            public function getRoutineId(): string
            {
                return $this->routine;
            }

            /** @param array<string, mixed> $result */
            public function setResult(array $result): void
            {
                $this->result = $result;
            }
        };
    }
}
