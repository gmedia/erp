<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;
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
    public function __construct(private readonly CoretaxRecordValueFormatter $formatter) {}

    /**
     * @param  iterable<int, Model|array<string, mixed>>  $records  record/baris ber-atribut sesuai `fields` template
     * @param  array<string, mixed>  $header  metadata batch (schema_version, periode, NPWP/NITKU, is_simulation)
     */
    public function render(CoretaxExportTemplate $template, iterable $records, array $header): string
    {
        $config = $this->mappingConfig($template);
        $root = $this->requiredString($config, 'root_element');
        $item = $this->requiredString($config, 'item_element');
        $fields = $this->fieldMap($config);
        $headerFields = $this->headerFields($config, $header);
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
        foreach ($headerFields as $name) {
            $writer->writeElement($name, $this->xmlSafe($this->formatter->scalar($header[$name] ?? null)));
        }
        $writer->endElement();

        foreach ($records as $record) {
            $writer->startElement($item);
            foreach ($fields as $tag => $attribute) {
                $writer->writeElement($tag, $this->xmlSafe($this->formatter->text($record, $attribute)));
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
     * Buang karakter di luar rentang XML 1.0 (mis. kontrol) agar nama bebas-ketik tidak merusak
     * dokumen. Escape `& < >` ditangani XMLWriter, bukan penggabungan string.
     */
    private function xmlSafe(string $value): string
    {
        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
    }

    /**
     * Daftar kunci header yang ditulis. `mapping_config.header` dihormati bila terisi; bila tidak,
     * seluruh metadata batch dipakai apa adanya.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $header
     * @return list<string>
     */
    private function headerFields(array $config, array $header): array
    {
        $configured = $config['header'] ?? null;

        if (! is_array($configured) || $configured === []) {
            return array_keys($header);
        }

        return array_values(array_filter($configured, is_string(...)));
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
            if (! $dom->loadXML($xml, LIBXML_NONET)) {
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
