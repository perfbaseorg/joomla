<?php

/*
 * Small stand-ins for Joomla's console command and HTTP client, used when the
 * real packages are not there. They are not development dependencies: on PHP
 * 8.1 Composer refuses what they pull in, for security advisories.
 */

namespace Joomla\Console\Command {
    use Symfony\Component\Console\Input\InputDefinition;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Input\InputOption;
    use Symfony\Component\Console\Output\OutputInterface;

    if (!class_exists(AbstractCommand::class)) {
        abstract class AbstractCommand
        {
            private string $name;

            private InputDefinition $definition;

            public function __construct(?string $name = null)
            {
                $this->name = (string) $name;
                $this->definition = new InputDefinition();
                $this->configure();
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function setDescription(string $description): void
            {
            }

            public function addOption(string $name, $shortcut = null, ?int $mode = null, string $description = ''): void
            {
                $this->definition->addOption(new InputOption($name, $shortcut, $mode, $description));
            }

            public function execute(InputInterface $input, OutputInterface $output): int
            {
                $input->bind($this->definition);

                return $this->doExecute($input, $output);
            }

            protected function configure(): void
            {
            }

            abstract protected function doExecute(InputInterface $input, OutputInterface $output): int;
        }
    }
}

namespace Joomla\Http {
    if (!class_exists(Http::class)) {
        /** What Joomla's client and its cURL transport do with the options the sender sets. */
        class Http
        {
            /** @var array<string, mixed> */
            private array $options;

            /** @param array<string, mixed> $options */
            public function __construct(array $options = [])
            {
                $this->options = $options;
            }

            /** @param array<string, string> $headers */
            public function post(string $url, $data, array $headers = [], ?int $timeout = null): object
            {
                $lines = ['Expect:'];
                foreach ($headers as $name => $value) {
                    $lines[] = "$name: $value";
                }
                $handle = curl_init();
                // The transport's own options first, then the caller's: the order matters to cURL.
                curl_setopt_array($handle, array_replace([
                    CURLOPT_POST => true,
                    CURLOPT_URL => $url,
                    CURLOPT_HTTPHEADER => $lines,
                    CURLOPT_TIMEOUT => (int) $timeout,
                    CURLOPT_FOLLOWLOCATION => (bool) ($this->options['follow_location'] ?? true),
                    CURLOPT_RETURNTRANSFER => true,
                ], $this->options['transport.curl'] ?? []));
                $body = curl_exec($handle);
                if (!is_string($body)) {
                    throw new \RuntimeException(curl_error($handle));
                }

                return new class ((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body) {
                    public function __construct(private int $status, private string $body)
                    {
                    }

                    public function getStatusCode(): int
                    {
                        return $this->status;
                    }

                    public function getBody(): string
                    {
                        return $this->body;
                    }
                };
            }
        }
    }
}
