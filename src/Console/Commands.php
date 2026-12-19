<?php

declare(strict_types=1);

namespace Webrium\Mcp\Console;

use Symfony\Component\Console\Command\Command;

/**
 * The console commands of this package.
 *
 * The package announces this class in composer.json (extra.webrium.commands),
 * so `php webrium` registers the commands without any project setup. For a
 * console without package discovery, register them by hand:
 *
 * ```php
 * foreach (\Webrium\Mcp\Console\Commands::commands() as $command) {
 *     $application->add($command);
 * }
 * ```
 */
final class Commands
{
    /**
     * @return list<Command>
     */
    public static function commands(): array
    {
        return [
            new InstallCommand(),
            new MakeToolCommand(),
            new ListCommand(),
            new ServeCommand(),
        ];
    }
}
