<?php

declare(strict_types=1);

namespace Webrium\Mcp\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Generates an MCP tool class marked with #[McpTool].
 */
final class MakeToolCommand extends Command
{
    public const DEFAULT_PATH = 'app/Mcp/Tools';

    public const DEFAULT_NAMESPACE = 'App\\Mcp\\Tools';

    public function __construct()
    {
        parent::__construct('make:mcp-tool');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Create a new MCP tool class')
            ->addArgument('name', InputArgument::REQUIRED, 'Class name, e.g. CreateBot or Bots/CreateBot')
            ->addOption('tool', null, InputOption::VALUE_REQUIRED, 'Tool name exposed to clients (defaults to the snake_case class name)')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Directory for the class', self::DEFAULT_PATH)
            ->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Namespace of the directory', self::DEFAULT_NAMESPACE)
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite an existing file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = trim(str_replace('\\', '/', (string) $input->getArgument('name')), '/');
        $segments = explode('/', $name);

        foreach ($segments as $segment) {
            if (preg_match('/^[A-Z][A-Za-z0-9_]*$/', $segment) !== 1) {
                $output->writeln(sprintf('<error>"%s" is not a valid class name: use StudlyCase segments such as Bots/CreateBot.</error>', $name));

                return self::FAILURE;
            }
        }

        $class = (string) array_pop($segments);
        $namespace = trim((string) $input->getOption('namespace'), '\\');

        if ($segments !== []) {
            $namespace .= '\\' . implode('\\', $segments);
        }

        $tool = (string) ($input->getOption('tool') ?? self::snake($class));

        if (preg_match('/^[A-Za-z0-9_.\-]{1,128}$/', $tool) !== 1) {
            $output->writeln(sprintf('<error>"%s" is not a valid tool name: use letters, digits, "_", "-" and ".".</error>', $tool));

            return self::FAILURE;
        }

        $directory = ServerLoader::absolute(rtrim((string) $input->getOption('path'), '/\\'));

        if ($segments !== []) {
            $directory .= DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
        }

        $file = $directory . DIRECTORY_SEPARATOR . $class . '.php';

        if (is_file($file) && !$input->getOption('force')) {
            $output->writeln(sprintf('<error>%s already exists. Use --force to overwrite it.</error>', $file));

            return self::FAILURE;
        }

        $contents = Stub::render('tool', [
            'namespace' => $namespace,
            'class' => $class,
            'tool' => $tool,
        ]);

        if (!Stub::write($file, $contents)) {
            $output->writeln(sprintf('<error>Could not write %s.</error>', $file));

            return self::FAILURE;
        }

        $output->writeln(sprintf('<info>Created MCP tool "%s":</info> %s', $tool, $file));

        return self::SUCCESS;
    }

    /**
     * Convert a StudlyCase class name to snake_case, e.g. CreateBot => create_bot.
     */
    public static function snake(string $class): string
    {
        return strtolower((string) preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1_$2', $class));
    }
}
