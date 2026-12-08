<?php

namespace App\Support\I18n;

use Illuminate\Translation\FileLoader;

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
        $output = parent::loadJsonPaths($locale);

        foreach (array_merge($this->jsonPaths, $this->paths) as $path) {
            foreach (LocaleCatalog::moduleFiles($locale, $path) as $file) {
                $output = array_replace_recursive($output, LocaleCatalog::loadFile($file));
            }
        }

        return $output;
    }
}
