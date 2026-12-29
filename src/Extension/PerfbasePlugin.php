<?php

namespace Perfbase\Plugin\System\Perfbase\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;
use Perfbase\Plugin\System\Perfbase\Buffer\Buffering;
use Perfbase\Plugin\System\Perfbase\Buffer\DatabaseBuffer;
use Perfbase\Plugin\System\Perfbase\Config\ConfigResolver;
use Perfbase\Plugin\System\Perfbase\Console\ClearCommand;
use Perfbase\Plugin\System\Perfbase\Console\SendCommand;
use Perfbase\Plugin\System\Perfbase\Console\ShowCommand;
use Perfbase\Plugin\System\Perfbase\Lifecycle\AbstractJoomlaProfiler;
use Perfbase\Plugin\System\Perfbase\Lifecycle\CliLifecycle;
use Perfbase\Plugin\System\Perfbase\Lifecycle\HttpRequestLifecycle;
use Perfbase\Plugin\System\Perfbase\Support\ErrorHandler;
use Perfbase\SDK\Perfbase;

class PerfbasePlugin extends CMSPlugin implements SubscriberInterface
{
    use ErrorHandler;

    /** The routine of Joomla's scheduled tasks. */
    public const TASK = 'plg_system_perfbase.send';

    /** @var bool */
    protected $autoloadLanguage = true;

    private ConfigResolver $configResolver;

    private ?Perfbase $perfbase;

    /**
     * @var array<string, mixed>
     */
    private array $config = [];

    private ?AbstractJoomlaProfiler $activeLifecycle = null;

    private bool $booted = false;

    private bool $shutdownRegistered = false;

    private bool $stopped = false;

    /** @var array<string, mixed> Replacements for Joomla's services, see Buffering */
    private array $services = [];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        DispatcherInterface $subject,
        array $config = [],
        ?ConfigResolver $configResolver = null,
        ?Perfbase $perfbase = null
    ) {
        parent::__construct($subject, $config);

        $this->configResolver = $configResolver ?? new ConfigResolver();
        $this->perfbase = $perfbase;
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterInitialise' => 'onAfterInitialise',
            'onAfterRoute' => 'onAfterRoute',
            'onAfterDispatch' => 'onAfterDispatch',
            'onAfterRespond' => 'onAfterRespond',
            'application.before_execute' => 'onConsoleStart',
            'onTaskOptionsList' => 'onTaskOptionsList',
            'onExecuteTask' => 'onExecuteTask',
            'onExtensionAfterSave' => 'onExtensionAfterSave',
        ];
    }

    /** @param array<string, mixed> $services */
    public function setServices(array $services): void
    {
        $this->services = $services;
    }

    /** Adds the commands to Joomla's console application. */
    public function onConsoleStart(): void
    {
        $application = $this->getApplicationInstance();

        if ($application === null || !method_exists($application, 'addCommand')) {
            return;
        }

        $this->boot();
        $application->addCommand(new SendCommand($this->buffering($this->config)));
        $application->addCommand(new ClearCommand($this->buffering($this->config)));
        $application->addCommand(new ShowCommand($this->buffering($this->config)));
    }

    /** Offers the sending routine under System, Scheduled Tasks. */
    public function onTaskOptionsList(EventInterface $event): void
    {
        $this->loadLanguage();
        $event->getArgument('subject')->addOptions([self::TASK => 'PLG_SYSTEM_PERFBASE_TASK_SEND']);
    }

    public function onExecuteTask(EventInterface $event): void
    {
        if (!method_exists($event, 'getRoutineId') || $event->getRoutineId() !== self::TASK) {
            return;
        }

        // Joomla can run tasks during a web request. Sending is never profiled.
        if ($this->activeLifecycle !== null) {
            $this->activeLifecycle->discard();
        }

        $this->boot();

        try {
            [$worked, $message] = $this->buffering($this->config)->send();
        } catch (\Throwable $e) {
            [$worked, $message] = [false, sprintf('the trace buffer cannot be used (%s).', get_class($e))];
            $this->log($message);
        }

        // Joomla's task status: 0 is OK, 5 is failed ("knockout").
        /** @phpstan-ignore method.notFound */
        $event->setResult(['status' => $worked ? 0 : 5, 'output' => $message]);
    }

    /** Says on saving the settings what would keep buffered traces from being sent. */
    public function onExtensionAfterSave(Event $event): void
    {
        $arguments = $event->getArguments();
        // Named from Joomla 5 on, numbered in 4.4.
        $context = $arguments['context'] ?? $arguments[0] ?? '';
        $extension = $arguments['subject'] ?? $arguments[1] ?? null;

        if (
            $context !== 'com_plugins.plugin'
            || !is_object($extension)
            || ($extension->element ?? '') !== 'perfbase'
            || ($extension->folder ?? '') !== 'system'
        ) {
            return;
        }

        try {
            $params = json_decode((string) ($extension->params ?? ''), true);
            $buffering = $this->buffering($this->configResolver->resolve(is_array($params) ? $params : []));

            if ($buffering->configuredMode() === 'sync') {
                return;
            }

            $this->loadLanguage();
            $application = $this->getApplicationInstance();

            if ($application === null || !method_exists($application, 'enqueueMessage')) {
                return;
            }

            if ($buffering->problem() !== null) {
                $application->enqueueMessage('Perfbase: ' . $buffering->problem(), 'warning');
            } elseif (!$this->hasSendingTask()) {
                $application->enqueueMessage(Text::_('PLG_SYSTEM_PERFBASE_NO_TASK'), 'warning');
            }
        } catch (\Throwable $e) {
            $this->handleProfilingError($e, $this->config, 'after_save');
        }
    }

    public function onAfterInitialise(): void
    {
        $this->boot();

        if (!$this->configResolver->isEnabled($this->config) || $this->activeLifecycle !== null) {
            return;
        }

        try {
            $application = $this->getApplicationInstance();

            if ($application === null) {
                return;
            }

            $this->activeLifecycle = $this->createLifecycleForContext($application);

            // Sending at once needs nothing new.
            if ($this->buffering($this->config)->configuredMode() !== 'sync') {
                $this->activeLifecycle->useBuffering($this->buffering($this->config));
            }

            $this->activeLifecycle->startProfiling();
            $this->registerShutdownFallback();
        } catch (\Throwable $e) {
            $this->handleProfilingError($e, $this->config, 'after_initialise');
        }
    }

    public function onAfterRoute(): void
    {
        if ($this->activeLifecycle instanceof HttpRequestLifecycle) {
            $this->activeLifecycle->addRoutingContext();
        }
    }

    public function onAfterDispatch(): void
    {
        if ($this->activeLifecycle instanceof HttpRequestLifecycle) {
            $this->activeLifecycle->addDispatchContext();
        }
    }

    public function onAfterRespond(): void
    {
        if ($this->activeLifecycle instanceof HttpRequestLifecycle) {
            $this->activeLifecycle->addFinalAttributes();
        }

        $this->stopActiveLifecycle();
    }

    public function onShutdownFallback(): void
    {
        if ($this->activeLifecycle instanceof HttpRequestLifecycle) {
            $this->activeLifecycle->addFinalAttributes();
        }

        $this->stopActiveLifecycle();
    }

    /**
     * @return array<string, mixed>
     */
    public function getResolvedConfig(): array
    {
        return $this->config;
    }

    public function getActiveLifecycle(): ?AbstractJoomlaProfiler
    {
        return $this->activeLifecycle;
    }

    public function getPerfbase(): ?Perfbase
    {
        return $this->perfbase;
    }

    /** @param array<string, mixed> $config */
    private function buffering(array $config): Buffering
    {
        return new Buffering($config, function (string $message): void {
            $this->log($message);
        }, $this->services);
    }

    private function log(string $message): void
    {
        if ($this->config['log_errors'] ?? true) {
            $this->logProfilingError('Perfbase: ' . $message);
        }
    }

    private function hasSendingTask(): bool
    {
        $database = $this->services['database'] ?? static fn (): DatabaseInterface
            => Factory::getContainer()->get(DatabaseInterface::class);
        /** @var DatabaseInterface $db */
        $db = $database();
        $type = self::TASK;
        $query = DatabaseBuffer::newQuery($db);
        $query->select('COUNT(*)')
            ->from('#__scheduler_tasks')
            ->where('type = :type')
            ->where('state = 1')
            ->bind(':type', $type);

        return (int) $db->setQuery($query)->loadResult() > 0;
    }

    private function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;
        $this->config = $this->configResolver->resolve($this->readPluginParams());

        if (!$this->configResolver->isEnabled($this->config)) {
            return;
        }

        foreach ($this->configResolver->validate($this->config) as $field => $message) {
            $this->handleProfilingError(
                new \RuntimeException(sprintf('Invalid config for %s: %s', $field, $message)),
                $this->config,
                'config'
            );
        }

        if ($this->perfbase !== null) {
            return;
        }

        try {
            $this->perfbase = new Perfbase($this->configResolver->buildSdkConfig($this->config));
        } catch (\Throwable $e) {
            $this->perfbase = null;
            $this->handleProfilingError($e, $this->config, 'sdk_init');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readPluginParams(): array
    {
        if (isset($this->params) && method_exists($this->params, 'toArray')) {
            /** @var array<string, mixed> $params */
            $params = $this->params->toArray();

            return $params;
        }

        return [];
    }

    private function registerShutdownFallback(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }

        $this->shutdownRegistered = true;
        register_shutdown_function([$this, 'onShutdownFallback']);
    }

    private function stopActiveLifecycle(): void
    {
        if ($this->stopped || $this->activeLifecycle === null) {
            return;
        }

        $this->stopped = true;
        $this->activeLifecycle->stopProfiling();
    }

    private function createLifecycleForContext(object $application): AbstractJoomlaProfiler
    {
        if (method_exists($application, 'isClient') && $application->isClient('cli')) {
            return new CliLifecycle($application, $this->perfbase, $this->config);
        }

        return new HttpRequestLifecycle($application, $this->perfbase, $this->config);
    }

    private function getApplicationInstance(): ?object
    {
        // Joomla keeps the property private: only the method reaches it from here.
        return $this->getApplication();
    }
}
