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
        $files = array_values(array_filter(glob(rtrim($directory, '/\\') . '/*.php') ?: [], 'is_file'));
        sort($files, SORT_STRING);

        $definitions = [];

        foreach ($files as $file) {
            $items = require $file;

            if (! is_array($items) || ! array_is_list($items)) {
                throw new RuntimeException("Seeder definition file [{$file}] must return a list of definitions.");
            }

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    throw new RuntimeException("Seeder definition file [{$file}] item #{$index} must be an array.");
                }
            }

            array_push($definitions, ...$items);
        }

        return $definitions;
    }

    /**
     * Fail loudly when two definitions (at any depth, via `child`) share a
     * `name`, instead of letting `updateOrCreate` silently overwrite one.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, true>  $seen
     */
    protected function assertUniqueNames(array $items, string $label, array &$seen = []): void
    {
        foreach ($items as $item) {
            $name = $item['name'] ?? null;

            if (! is_string($name) || $name === '') {
                throw new RuntimeException("Duplicate-check failed: a {$label} definition has no string [name].");
            }

            if (isset($seen[$name])) {
                throw new RuntimeException("Duplicate {$label} name [{$name}] across monolithic and modular definitions.");
            }

            $seen[$name] = true;

            $children = $item['child'] ?? [];

            if (is_array($children) && $children !== []) {
                $this->assertUniqueNames($children, $label, $seen);
            }
        }
    }
}
