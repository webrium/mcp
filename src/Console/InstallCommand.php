<?php

declare(strict_types=1);

namespace Webrium\Mcp\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates the MCP server definition file and the tools directory.
 */
final class InstallCommand extends Command
{
    public function __construct()
    {
        parent::__construct('mcp:install');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Create the MCP server definition (app/Mcp/server.php)')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Server name reported to clients', 'Webrium')
            ->addOption('host', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Hostname the HTTP endpoint is served under, e.g. example.com')
            ->addOption('server', null, InputOption::VALUE_REQUIRED, 'Path of the server definition file', ServerLoader::DEFAULT_PATH)
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite an existing file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = ServerLoader::absolute((string) $input->getOption('server'));
        $name = trim((string) $input->getOption('name'));

        if ($name === '' || preg_match('/[\'\\\\]/', $name) === 1) {
            $output->writeln('<error>The server name must not be empty or contain quotes or backslashes.</error>');

            return self::FAILURE;
        }

        /** @var list<string> $hosts */
        $hosts = array_values(array_filter(array_map(
            static fn (mixed $host): string => strtolower(trim((string) $host)),
            (array) $input->getOption('host'),
        )));

        foreach ($hosts as $host) {
            if (preg_match('/^(\*|[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*)$/', $host) !== 1) {
                $output->writeln(sprintf('<error>"%s" is not a valid hostname.</error>', $host));

                return self::FAILURE;
            }
        }

        if (is_file($file) && !$input->getOption('force')) {
            $output->writeln(sprintf('<error>%s already exists. Use --force to overwrite it.</error>', $file));

            return self::FAILURE;
        }

        $tools = dirname($file) . DIRECTORY_SEPARATOR . 'Tools';

        if (!is_dir($tools) && !@mkdir($tools, 0775, true) && !is_dir($tools)) {
            $output->writeln(sprintf('<error>Could not create %s.</error>', $tools));

            return self::FAILURE;
        }

        $hostsCode = $hosts === []
            ? '// $server->allowHosts(\'example.com\');'
            : '$server->allowHosts(' . implode(', ', array_map(static fn (string $host): string => "'" . $host . "'", $hosts)) . ');';

        if (!Stub::write($file, Stub::render('server', ['name' => $name, 'hosts' => $hostsCode]))) {
            $output->writeln(sprintf('<error>Could not write %s.</error>', $file));

            return self::FAILURE;
        }

        $output->writeln(sprintf('<info>Created</info> %s', $file));
        $output->writeln('');
        $output->writeln('Next steps:');
        $output->writeln('  1. Create a tool:        php webrium make:mcp-tool CreateBot');
        $output->writeln("  2. Serve it over HTTP:   McpRoute::register('/mcp', fn () => require app_path('Mcp/server.php'));");
        $output->writeln('  3. Check what is served: php webrium mcp:list');

        return self::SUCCESS;
    }
}
