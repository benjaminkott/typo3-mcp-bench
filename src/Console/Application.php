<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console;

use Symfony\Component\Console\Application as BaseApplication;
use TYPO3\McpBench\Bench;
use TYPO3\McpBench\Console\Command\BaselinePinCommand;
use TYPO3\McpBench\Console\Command\BaselineShowCommand;
use TYPO3\McpBench\Console\Command\CasesImportCommand;
use TYPO3\McpBench\Console\Command\CasesListCommand;
use TYPO3\McpBench\Console\Command\CasesValidateCommand;
use TYPO3\McpBench\Console\Command\DoctorCommand;
use TYPO3\McpBench\Console\Command\FixtureCaptureCommand;
use TYPO3\McpBench\Console\Command\JudgeCommand;
use TYPO3\McpBench\Console\Command\McpInspectCommand;
use TYPO3\McpBench\Console\Command\ReportCommand;
use TYPO3\McpBench\Console\Command\RunCommand;
use TYPO3\McpBench\Console\Command\RunsListCommand;
use TYPO3\McpBench\Console\Command\RunsMigrateCommand;
use TYPO3\McpBench\Console\Command\ServeCommand;
use TYPO3\McpBench\Console\Command\SubjectBuildCommand;
use TYPO3\McpBench\Console\Command\SubjectInspectCommand;
use TYPO3\McpBench\Console\Command\SubjectListCommand;
use TYPO3\McpBench\Console\Command\SuiteListCommand;
use TYPO3\McpBench\Console\Command\TargetResetCommand;
use TYPO3\McpBench\Console\Command\TargetSetupCommand;
use TYPO3\McpBench\Console\Command\TargetStatusCommand;
use TYPO3\McpBench\Console\Command\TaxCommand;
use TYPO3\McpBench\Console\Command\WebExportCommand;

/**
 * The `bench` CLI.
 *
 * Command names are grouped by the noun they act on, so `bench list` shows the
 * workflow in the order it is actually used: check the environment, curate the
 * cases, build a target, sweep, judge, report, publish.
 */
final class Application extends BaseApplication
{
    public function __construct(Bench $bench)
    {
        parent::__construct('typo3-mcp-bench', '1.0.0-dev');

        $this->addCommands([
            new DoctorCommand($bench),

            new CasesListCommand($bench),
            new CasesValidateCommand($bench),
            new CasesImportCommand($bench),

            new FixtureCaptureCommand($bench),

            new SubjectListCommand($bench),
            new SuiteListCommand($bench),
            new SubjectBuildCommand($bench),
            new SubjectInspectCommand($bench),

            new TargetSetupCommand($bench),
            new TargetStatusCommand($bench),
            new TargetResetCommand($bench),

            new RunCommand($bench),
            new JudgeCommand($bench),
            new ReportCommand($bench),
            new RunsListCommand($bench),
            new RunsMigrateCommand($bench),

            new BaselinePinCommand($bench),
            new BaselineShowCommand($bench),

            new McpInspectCommand($bench),
            new TaxCommand($bench),

            new WebExportCommand($bench),
            new ServeCommand($bench),
        ]);
    }
}
