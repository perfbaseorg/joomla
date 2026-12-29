<?php

namespace Perfbase\Plugin\System\Perfbase\Console;

use Joomla\Console\Command\AbstractCommand;
use Perfbase\Plugin\System\Perfbase\Buffer\BufferException;
use Perfbase\Plugin\System\Perfbase\Buffer\Buffering;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class ClearCommand extends AbstractCommand
{
    private Buffering $buffering;

    public function __construct(Buffering $buffering)
    {
        $this->buffering = $buffering;
        parent::__construct('perfbase:clear');
    }

    protected function configure(): void
    {
        $this->setDescription('Delete the buffered Perfbase traces without sending them');
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Do not ask first');
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $unusable = $this->buffering->unusable();

            if ($unusable !== null) {
                [$worked, $message] = $unusable;
                $output->writeln($message);

                return $worked ? 0 : 1;
            }

            $buffer = $this->buffering->buffer();
            assert($buffer !== null);
            $waiting = $buffer->count();
            $style = new SymfonyStyle($input, $output);

            if (
                $waiting === 0
                || (!$input->getOption('force') && !$style->confirm("Delete $waiting waiting traces unsent?", false))
            ) {
                $output->writeln('Nothing was deleted.');

                return 0;
            }

            $output->writeln(sprintf('Deleted %d traces.', $buffer->clear()));
            $buffer->renewCachedBytes();

            return 0;
        } catch (\Throwable $e) {
            $message = sprintf('the trace buffer cannot be used (%s).', BufferException::describe($e));
            $this->buffering->log($message);
            $output->writeln('Perfbase: ' . $message);

            return 1;
        }
    }
}
