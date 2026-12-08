<?php

namespace App\Support\I18n;

use Illuminate\Translation\FileLoader;
use RuntimeException;

/**
 * FileLoader that also reads `{path}/{locale}/*.json` module files, deep-merged
 * after the standard `{path}/{locale}.json` result.
 */
class ModularFileLoader extends FileLoader
{
    /**
     * @param  string  $locale
     * @return array<string, mixed>
     */
    protected function loadJsonPaths($locale)
    {
        $output = [];

        foreach (array_unique(array_merge($this->jsonPaths, $this->paths)) as $path) {
            $root = "{$path}/{$locale}.json";

            if ($this->files->exists($root)) {
                $decoded = json_decode($this->files->get($root), true);

                if (! is_array($decoded)) {
                    throw new RuntimeException("Translation file [{$root}] contains an invalid JSON structure.");
                }

                // Laravel precedence: later paths override earlier ones on the root file.
                $output = array_merge($output, $decoded);
            }

            foreach (LocaleCatalog::moduleFiles($locale, $path) as $file) {
                $output = LocaleCatalog::mergeStrict($output, LocaleCatalog::loadFile($file), $file);
            }
        }

        return $output;
    }
}
