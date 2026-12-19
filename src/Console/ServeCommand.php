<?php

declare(strict_types=1);

namespace Webrium\Mcp\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Serves the MCP server over stdio, for clients that launch it as a local
 * process (e.g. `php webrium mcp:serve` in a desktop client's configuration).
 *
 * STDOUT carries the protocol, so nothing else may be written to it; errors
 * are reported on STDERR.
 */
final class ServeCommand extends Command
{
    /**
     * @param resource|null $input  Defaults to STDIN
     * @param resource|null $output Defaults to STDOUT
     */
    public function __construct(private $input = null, private $output = null)
    {
        parent::__construct('mcp:serve');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Serve the MCP server over stdio')
            ->addOption('server', null, InputOption::VALUE_REQUIRED, 'Path to the server definition file', ServerLoader::DEFAULT_PATH);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        try {
            $server = ServerLoader::load(ServerLoader::absolute((string) $input->getOption('server')));
        } catch (\Throwable $e) {
            $errors->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        }

        return $server->serveStdio($this->input ?? STDIN, $this->output ?? STDOUT);
    }
}
