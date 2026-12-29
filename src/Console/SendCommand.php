<?php

namespace Perfbase\Plugin\System\Perfbase\Console;

use Joomla\Console\Command\AbstractCommand;
use Perfbase\Plugin\System\Perfbase\Buffer\BufferException;
use Perfbase\Plugin\System\Perfbase\Buffer\Buffering;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SendCommand extends AbstractCommand
{
    private Buffering $buffering;

    public function __construct(Buffering $buffering)
    {
        $this->buffering = $buffering;
        parent::__construct('perfbase:sync');
    }

    protected function configure(): void
    {
        $this->setDescription('Send the buffered Perfbase traces');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what is waiting and send nothing');
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $unusable = $this->buffering->unusable();

            if ($unusable === null && $input->getOption('dry-run')) {
                $buffer = $this->buffering->buffer();
                assert($buffer !== null);
                $unusable = [true, sprintf('%d traces waiting (%d bytes).', $buffer->count(), $buffer->bytes())];
            }

            [$worked, $message] = $unusable ?? $this->buffering->send();
        } catch (\Throwable $e) {
            [$worked, $message] = [false, sprintf('the trace buffer cannot be used (%s).', BufferException::describe($e))];
            $this->buffering->log($message);
        }

        $output->writeln($worked ? $message : 'Perfbase: ' . $message);

        return $worked ? 0 : 1;
    }
}
