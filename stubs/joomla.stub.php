<?php

namespace Joomla\CMS\Extension;

interface PluginInterface
{
}

namespace Joomla\CMS\Plugin;

use Joomla\Event\DispatcherInterface;

class CMSPlugin
{
    private ?object $application = null;

    protected object $params;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(DispatcherInterface $subject, array $config = [])
    {
    }

    protected function getApplication(): ?object
    {
        return $this->application;
    }

    public function setApplication(object $application): void
    {
        $this->application = $application;
    }

    public function loadLanguage(string $extension = '', string $basePath = ''): bool
    {
        return true;
    }
}

namespace Joomla\CMS;

use Joomla\DI\Container;

class Factory
{
    public static function getContainer(): Container
    {
        return new Container();
    }
}

namespace Joomla\DI;

class Container
{
    public function get(string $id): mixed
    {
        return null;
    }
}

namespace Joomla\CMS\Cache;

interface CacheControllerFactoryInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function createCacheController(string $type = 'output', array $options = []): object;
}

namespace Joomla\CMS\Http;

class HttpFactory
{
    /**
     * @param array<string, mixed> $options
     * @param array<int, string>|string|null $adapters
     */
    public static function getHttp(array $options = [], array|string|null $adapters = null): \Joomla\Http\Http
    {
        return new \Joomla\Http\Http($options);
    }
}

namespace Joomla\CMS\Language;

class Text
{
    public static function _(string $string): string
    {
        return $string;
    }
}

namespace Joomla\Console\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

abstract class AbstractCommand
{
    public function __construct(?string $name = null)
    {
    }

    public function setDescription(string $description): void
    {
    }

    public function addOption(string $name, mixed $shortcut = null, ?int $mode = null, string $description = ''): void
    {
    }

    protected function configure(): void
    {
    }

    abstract protected function doExecute(InputInterface $input, OutputInterface $output): int;
}

namespace Joomla\Http;

class Response
{
    public function getStatusCode(): int
    {
        return 200;
    }

    public function getBody(): string
    {
        return '';
    }
}

class Http
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [])
    {
    }

    /**
     * @param array<string, string> $headers
     */
    public function post(string $url, mixed $data, array $headers = [], ?int $timeout = null): Response
    {
        return new Response();
    }
}
