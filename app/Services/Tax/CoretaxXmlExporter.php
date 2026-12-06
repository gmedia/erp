<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;
use DateTimeInterface;
use DOMDocument;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;
use XMLWriter;

/**
 * Generator XML Coretax native (blueprint T1A §5.4). Seluruh struktur dibaca dari
 * `mapping_config` template, tanpa skema XML yang ditanam di kode.
 *
 * Tulisan dibangun di memori (XMLWriter::openMemory), tanpa berkas sementara di container.
 * Hasil divalidasi ulang dengan DOMDocument terhadap root dan elemen wajib dari template.
 */
class CoretaxXmlExporter
{
    /**
     * @param  iterable<int, Model>  $records  record ber-atribut sesuai `fields` template
     * @param  array<string, mixed>  $header  metadata batch (schema_version, periode, NPWP/NITKU, is_simulation)
     */
    public function render(CoretaxExportTemplate $template, iterable $records, array $header): string
    {
        $config = $this->mappingConfig($template);
        $root = $this->requiredString($config, 'root_element');
        $item = $this->requiredString($config, 'item_element');
        $fields = $this->fieldMap($config);
        $namespace = $template->xml_namespace;

        $writer = new XMLWriter;
        $writer->openMemory();
        $writer->setIndent(false);
        $writer->startDocument('1.0', 'UTF-8');

        if ($namespace !== null && $namespace !== '') {
            $writer->startElementNs(null, $root, $namespace);
        } else {
            $writer->startElement($root);
        }

        $writer->startElement('Header');
        foreach ($header as $name => $value) {
            $writer->writeElement($name, $this->scalarText($value));
        }
        $writer->endElement();

        foreach ($records as $record) {
            $writer->startElement($item);
            foreach ($fields as $tag => $attribute) {
                $writer->writeElement($tag, $this->scalarText($record->{$attribute} ?? null));
            }
            $writer->endElement();
        }

        $writer->endElement();
        $writer->endDocument();

        $xml = $writer->outputMemory();

        $this->assertWellFormed($xml, $root, $item, array_keys($fields), $namespace);

        return $xml;
    }

    /**
     * @return array<string, mixed>
     */
    private function mappingConfig(CoretaxExportTemplate $template): array
    {
        if ($template->mapping_config === []) {
            throw new InvalidArgumentException('Template ekspor XML tidak memiliki mapping_config.');
        }

        return $template->mapping_config;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function requiredString(array $config, string $key): string
    {
        $value = $config[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("mapping_config.{$key} wajib berupa teks tidak kosong.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, string> tag XML => atribut record
     */
    private function fieldMap(array $config): array
    {
        $fields = $config['fields'] ?? null;

        if (! is_array($fields) || $fields === []) {
            throw new InvalidArgumentException('mapping_config.fields wajib berisi pemetaan tag ke atribut.');
        }

        $map = [];
        foreach ($fields as $tag => $attribute) {
            if (! is_string($tag) || ! is_string($attribute)) {
                throw new InvalidArgumentException('mapping_config.fields harus berupa pemetaan tag => atribut.');
            }
            $map[$tag] = $attribute;
        }

        return $map;
    }

    private function scalarText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Validasi struktur: well-formed, root & item sesuai template, dan setiap tag field hadir.
     *
     * @param  list<string>  $fieldTags
     */
    private function assertWellFormed(string $xml, string $root, string $item, array $fieldTags, ?string $namespace): void
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            if (! $dom->loadXML($xml)) {
                throw new RuntimeException('XML hasil ekspor tidak well-formed.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $documentRoot = $dom->documentElement;

        if ($documentRoot === null || $documentRoot->localName !== $root) {
            throw new RuntimeException('Root element XML tidak sesuai template.');
        }

        if (($namespace ?? '') !== (string) $documentRoot->namespaceURI) {
            throw new RuntimeException('Namespace XML tidak sesuai template.');
        }

        $ns = $namespace ?? '';
        $itemCount = $dom->getElementsByTagNameNS($ns, $item)->length;

        foreach ($fieldTags as $tag) {
            if ($itemCount > 0 && $dom->getElementsByTagNameNS($ns, $tag)->length < $itemCount) {
                throw new RuntimeException("Elemen wajib {$tag} tidak lengkap pada setiap item.");
            }
        }
    }
}
