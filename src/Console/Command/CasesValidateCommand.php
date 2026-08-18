<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Console\BenchCommand;

/**
 * Parses every case and reports what would break a sweep.
 *
 * Beyond schema validity it flags the two things that make a case useless
 * rather than invalid: a script check with no oracle to compare against, and a
 * lookup case with no trap — which means it cannot contribute to the
 * hallucination rate no matter how the answer comes out.
 */
#[AsCommand(name: 'cases:validate', description: 'Validate every case file')]
final class CasesValidateCommand extends BenchCommand
{
    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $files = glob($this->bench->paths->cases() . '/*/*.{yaml,yml}', \GLOB_BRACE) ?: [];
        $loader = $this->bench->cases();
        $errors = [];
        $warnings = [];
        $valid = 0;

        foreach ($files as $file) {
            try {
                $case = $loader->parse($file);
                ++$valid;

                if ($case->expect->script !== null && $case->oracle === null) {
                    $warnings[] = sprintf('%s: has a script check but no oracle — $ORACLE_FILE will be empty', $case->id);
                }
                if ($case->trap === null && $case->family === 'lookup') {
                    $warnings[] = sprintf('%s: no trap defined, so it cannot contribute to the hallucination rate', $case->id);
                }
                if ($case->needsJudge() && $case->oracle === null) {
                    $warnings[] = sprintf('%s: judged but has no oracle — the judge will grade without ground truth', $case->id);
                }
            } catch (BenchException $e) {
                $errors[] = $e->getMessage();
            }
        }

        foreach ($warnings as $warning) {
            $this->io->writeln(' <comment>warning</comment> ' . $warning);
        }
        foreach ($errors as $error) {
            $this->io->writeln(' <error>error</error>   ' . $error);
        }

        $this->io->newLine();
        if ($errors !== []) {
            $this->io->error(sprintf('%d of %d case file(s) are invalid', \count($errors), \count($files)));

            return Command::FAILURE;
        }
        $this->io->success(sprintf('%d case(s) valid, %d warning(s)', $valid, \count($warnings)));

        return Command::SUCCESS;
    }
}
