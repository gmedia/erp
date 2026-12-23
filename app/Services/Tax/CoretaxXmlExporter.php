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
 * Dua bentuk `mapping_config` didukung:
 * - datar: `header` + `item_element` + `fields` (satu elemen per record);
 * - bertingkat: `document`, pohon elemen seperti berkas resmi DJP (#1948). Setiap simpul `tag => nilai`:
 *   `'a.b'` = atribut konteks; `['value' => x]` = nilai tetap; `['nil' => true]` = `<Tag xsi:nil="true"/>`
 *   (prefiks `xsi` dideklarasikan di `root_attributes`); `['fields' => [...]]` = elemen induk;
 *   `['each' => 'a.b', 'fields' => [...]]` = elemen berulang untuk setiap isi daftar. Konteks akar
 *   memuat `header` (metadata batch) dan `records`; di dalam `each`, konteksnya isi daftar itu.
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

        return isset($config['document'])
            ? $this->renderDocument($template, $config, $records, $header)
            : $this->renderFlat($template, $config, $records, $header);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  iterable<int, Model|array<string, mixed>>  $records
     * @param  array<string, mixed>  $header
     */
    private function renderFlat(CoretaxExportTemplate $template, array $config, iterable $records, array $header): string
    {
        $root = $this->requiredString($config, 'root_element');
        $item = $this->requiredString($config, 'item_element');
        $fields = $this->fieldMap($config);
        $headerFields = $this->headerFields($config, $header);
        $namespace = $template->xml_namespace;
        $writer = $this->openDocument($root, $namespace);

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

        $xml = $this->closeDocument($writer);
        $dom = $this->assertWellFormed($xml, $root, $namespace);
        $this->assertItemsComplete($dom, $item, array_keys($fields), $namespace);

        return $xml;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  iterable<int, Model|array<string, mixed>>  $records
     * @param  array<string, mixed>  $header
     */
    private function renderDocument(CoretaxExportTemplate $template, array $config, iterable $records, array $header): string
    {
        $root = $this->requiredString($config, 'root_element');
        $writer = $this->openDocument($root, $template->xml_namespace);

        foreach ($config['root_attributes'] ?? [] as $name => $value) {
            $writer->writeAttribute($name, $value);
        }

        $this->writeNodes($writer, $config['document'], ['header' => $header, 'records' => $records]);

        $xml = $this->closeDocument($writer);
        $this->assertWellFormed($xml, $root, $template->xml_namespace);

        return $xml;
    }

    /**
     * @param  array<string, mixed>  $nodes
     * @param  Model|array<string, mixed>  $context
     */
    private function writeNodes(XMLWriter $writer, array $nodes, Model|array $context): void
    {
        foreach ($nodes as $tag => $node) {
            if (is_string($node)) {
                $this->writeLeaf($writer, $tag, $this->formatter->text($context, $node));

                continue;
            }

            if ($node === ['nil' => true]) {
                $writer->startElement($tag);
                $writer->writeAttribute('xsi:nil', 'true');
                $writer->endElement();

                continue;
            }

            if (! is_array($node) || (! array_key_exists('value', $node) && ! is_array($node['fields'] ?? null))) {
                throw new InvalidArgumentException("mapping_config.document: simpul {$tag} harus berupa atribut, value, nil, atau fields.");
            }

            if (array_key_exists('value', $node)) {
                $this->writeLeaf($writer, $tag, $this->formatter->scalar($node['value']));

                continue;
            }

            $children = isset($node['each']) ? data_get($context, $node['each']) : [$context];

            if (! is_iterable($children)) {
                throw new InvalidArgumentException("mapping_config.document: daftar untuk {$tag} tidak ada pada record.");
            }

            foreach ($children as $child) {
                $writer->startElement($tag);
                $this->writeNodes($writer, $node['fields'], $child);
                $writer->endElement();
            }
        }
    }

    /**
     * Isian kosong ditulis `<Tag/>` seperti berkas resmi DJP.
     */
    private function writeLeaf(XMLWriter $writer, string $tag, string $text): void
    {
        $writer->writeElement($tag, $text === '' ? null : $this->xmlSafe($text));
    }

    private function openDocument(string $root, ?string $namespace): XMLWriter
    {
        $writer = new XMLWriter;
        $writer->openMemory();
        $writer->setIndent(false);
        $writer->startDocument('1.0', 'UTF-8');

        if ($namespace !== null && $namespace !== '') {
            $writer->startElementNs(null, $root, $namespace);
        } else {
            $writer->startElement($root);
        }

        return $writer;
    }

    private function closeDocument(XMLWriter $writer): string
    {
        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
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
     * Validasi struktur dokumen: well-formed serta root dan namespace sesuai template.
     */
    private function assertWellFormed(string $xml, string $root, ?string $namespace): DOMDocument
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

        return $dom;
    }

    /**
     * Templat datar: setiap tag field wajib hadir pada setiap item.
     *
     * @param  list<string>  $fieldTags
     */
    private function assertItemsComplete(DOMDocument $dom, string $item, array $fieldTags, ?string $namespace): void
    {
        $ns = $namespace ?? '';
        $itemCount = $dom->getElementsByTagNameNS($ns, $item)->length;

        foreach ($fieldTags as $tag) {
            if ($itemCount > 0 && $dom->getElementsByTagNameNS($ns, $tag)->length < $itemCount) {
                throw new RuntimeException("Elemen wajib {$tag} tidak lengkap pada setiap item.");
            }
        }
    }
}
