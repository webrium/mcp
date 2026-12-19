<?php

declare(strict_types=1);

namespace Webrium\Mcp\Console;

/**
 * Renders the code templates in the stubs directory.
 *
 * @internal
 */
final class Stub
{
    /**
     * @param array<string, string> $replacements Placeholder name => value, for "{{ name }}" placeholders
     */
    public static function render(string $stub, array $replacements): string
    {
        $path = __DIR__ . '/stubs/' . $stub . '.stub';
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new \RuntimeException(sprintf('The stub "%s" could not be read.', $path));
        }

        foreach ($replacements as $name => $value) {
            $contents = str_replace('{{ ' . $name . ' }}', $value, $contents);
        }

        return $contents;
    }

    /**
     * Write a file, creating its directory when needed.
     */
    public static function write(string $file, string $contents): bool
    {
        $directory = dirname($file);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return false;
        }

        return file_put_contents($file, $contents) !== false;
    }
}
