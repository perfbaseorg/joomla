<?php

namespace Perfbase\Plugin\System\Perfbase\Console;

use Joomla\Console\Command\AbstractCommand;
use Perfbase\Plugin\System\Perfbase\Buffer\BufferException;
use Perfbase\Plugin\System\Perfbase\Buffer\Buffering;
use Perfbase\Plugin\System\Perfbase\Support\TraceText;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints the newest waiting trace. There is no option to run a command first:
 * Joomla's console commands are not profiled.
 */
class ShowCommand extends AbstractCommand
{
    private Buffering $buffering;

    public function __construct(Buffering $buffering)
    {
        $this->buffering = $buffering;
        parent::__construct('perfbase:show');
    }

    protected function configure(): void
    {
        $this->setDescription('Print the newest waiting Perfbase trace, without sending it');
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        if (!function_exists('perfbase_decode')) {
            $output->writeln('The installed Perfbase extension cannot print traces. Update it, then try again.');

            return 1;
        }

        try {
            $unusable = $this->buffering->unusable();

            if ($unusable !== null) {
                [$worked, $message] = $unusable;
                $output->writeln($worked
                    ? 'Traces are sent at once, so none is waiting. To keep them, set "Sending mode" in the '
                        . 'plugin\'s settings to the database or to files.'
                    : 'Perfbase: ' . $message);

                return 1;
            }

            $buffer = $this->buffering->buffer();
            assert($buffer !== null);
            $payload = $buffer->newest();
        } catch (\Throwable $e) {
            $message = sprintf('the waiting traces could not be read (%s).', BufferException::describe($e));
            $this->buffering->log($message);
            $output->writeln('Perfbase: ' . $message);

            return 1;
        }

        if ($payload === null) {
            $output->writeln('No trace is waiting.');

            return 0;
        }

        $trace = perfbase_decode($payload);

        if ($trace === false) {
            $output->writeln('The trace is damaged.');

            return 1;
        }

        foreach (TraceText::lines($trace) as $line) {
            // Raw: a trace may hold what looks like a colour tag.
            $output->writeln($line, OutputInterface::OUTPUT_RAW);
        }

        return 0;
    }
}
