<?php

namespace Database\Seeders\Concerns;

use RuntimeException;

trait LoadsModularDefinitions
{
    /**
     * Definitions returned by every `{directory}/*.php` file, sorted by file
     * name. A missing or empty directory (only `.gitkeep`) yields `[]`.
     *
     * @return list<array<string, mixed>>
     */
    protected function modularDefinitions(string $directory): array
    {
        $files = glob(rtrim($directory, '/\\') . '/*.php') ?: [];
        sort($files);

        $definitions = [];

        foreach ($files as $file) {
            $items = require $file;

            if (! is_array($items)) {
                throw new RuntimeException("Seeder definition file [{$file}] must return an array.");
            }

            array_push($definitions, ...array_values($items));
        }

        return $definitions;
    }
}
