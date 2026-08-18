<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;

/** Reports what each target is, and whether it is usable right now. */
#[AsCommand(name: 'target:status', description: 'Show the state of every configured target')]
final class TargetStatusCommand extends BenchCommand
{
    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();
        $ready = true;

        foreach ($config->targets as $name => $targetConfig) {
            $target = $this->bench->targets()->create($targetConfig, $config->provisionedSubjects());
            $reason = $target->unavailableReason();
            $this->io->section($name);
            if ($reason !== null) {
                $this->io->writeln(' <comment>not ready:</comment> ' . $reason);
                $ready = false;
                continue;
            }
            $rows = [];
            foreach ($target->describe() as $key => $value) {
                $rows[] = [$key, \is_scalar($value) ? (string)$value : json_encode($value)];
            }
            $this->io->table(['', ''], $rows);
        }

        return $ready ? Command::SUCCESS : Command::FAILURE;
    }
}
