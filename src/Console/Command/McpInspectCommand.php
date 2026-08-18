<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;
use TYPO3\McpBench\Sandbox\Sandbox;
use TYPO3\McpBench\Support\Json;

/**
 * Asks a server directly what it registers, with no model involved.
 *
 * Free, deterministic, and the first thing to run when a sweep reports that an
 * MCP server attached but no tool ever fired. It also produces the number the
 * tool ledger is read against: what the tool schemas cost in context before
 * anyone asks a question.
 */
#[AsCommand(name: 'mcp:inspect', description: 'List an MCP server\'s tools and what their schemas cost')]
final class McpInspectCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('server', InputArgument::OPTIONAL, 'Server name; omit to inspect every configured server')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit the inventory as JSON');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();
        $names = $input->getArgument('server') !== null
            ? [(string)$input->getArgument('server')]
            : array_keys($config->mcpServers);

        $sandbox = Sandbox::create($this->bench->paths, 'mcp-inspect', 'probe', null);
        $inventories = [];

        foreach ($names as $name) {
            $server = $config->mcpServer($name);
            $inventory = $this->bench->mcpProbe()->inspect($server, $sandbox, $this->bench->paths->root);
            $inventories[$name] = $inventory->toArray();

            if ($input->getOption('json')) {
                continue;
            }

            $this->io->section($name);
            $rows = [];
            foreach ($inventory->tools as $tool) {
                $rows[] = [
                    $tool->name,
                    number_format($tool->schemaBytes),
                    sprintf('%.0f%%', $inventory->totalSchemaBytes() > 0 ? 100 * $tool->schemaBytes / $inventory->totalSchemaBytes() : 0),
                    mb_substr(preg_replace('/\s+/', ' ', $tool->description) ?? '', 0, 70),
                ];
            }
            $this->io->table(['tool', 'schema bytes', 'share', 'description'], $rows);
            $this->io->writeln(sprintf(
                ' <info>%d tools · %s of schema registered on every request</info>',
                $inventory->toolCount(),
                number_format($inventory->totalSchemaBytes()) . ' bytes',
            ));
            // Bytes are what a probe can know. What a request is actually billed
            // depends on the tokeniser and on how much of each schema the client
            // forwards, so the number that matters comes from a measurement.
            $this->io->writeln(' <comment>Run `bench tax` for the token cost actually charged per request.</comment>');
            $this->io->newLine();
        }

        if ($input->getOption('json')) {
            $output->writeln(Json::encode($inventories, pretty: true));
        }

        return Command::SUCCESS;
    }
}
