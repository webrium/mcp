<?php

declare(strict_types=1);

namespace Webrium\Mcp\Console;

use Symfony\Component\Console\Command\Command;

/**
 * The console commands of this package, for registration in the "webrium" script:
 *
 * ```php
 * foreach (\Webrium\Mcp\Console\Commands::all() as $command) {
 *     $application->add($command);
 * }
 * ```
 */
final class Commands
{
    /**
     * @return list<Command>
     */
    public static function all(): array
    {
        return [
            new InstallCommand(),
            new MakeToolCommand(),
            new ListCommand(),
            new ServeCommand(),
        ];
    }
}
