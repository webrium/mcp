<?php

declare(strict_types=1);

namespace Webrium\Mcp\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Webrium\Mcp\Inspector;

/**
 * Lists the tools, resources, resource templates and prompts the server offers.
 */
final class ListCommand extends Command
{
    public function __construct()
    {
        parent::__construct('mcp:list');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('List the tools, resources and prompts of the MCP server')
            ->addOption('server', null, InputOption::VALUE_REQUIRED, 'Path to the server definition file', ServerLoader::DEFAULT_PATH)
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the full definitions as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $server = ServerLoader::load(ServerLoader::absolute((string) $input->getOption('server')));
            $inspector = new Inspector($server);
            $sections = [
                'Tools' => $inspector->tools(),
                'Resources' => $inspector->resources(),
                'Resource templates' => $inspector->resourceTemplates(),
                'Prompts' => $inspector->prompts(),
            ];
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        }

        if ($input->getOption('json')) {
            $output->writeln((string) json_encode(
                ['server' => ['name' => $server->getName(), 'version' => $server->getVersion()]] + array_combine(
                    ['tools', 'resources', 'resourceTemplates', 'prompts'],
                    array_values($sections),
                ),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));

            return self::SUCCESS;
        }

        $output->writeln(sprintf('<info>%s</info> %s', $server->getName(), $server->getVersion()));

        foreach ($sections as $title => $items) {
            $output->writeln('');
            $output->writeln(sprintf('<comment>%s (%d)</comment>', $title, count($items)));

            if ($items === []) {
                continue;
            }

            $table = new Table($output);
            $table->setHeaders(['Name', 'Description']);

            foreach ($items as $item) {
                $name = $item['name'] ?? '';
                $identifier = $item['uri'] ?? $item['uriTemplate'] ?? null;
                $table->addRow([
                    is_string($identifier) ? sprintf('%s (%s)', (string) $name, $identifier) : (string) $name,
                    (string) ($item['description'] ?? ''),
                ]);
            }

            $table->render();
        }

        return self::SUCCESS;
    }
}
