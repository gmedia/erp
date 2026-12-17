<?php

namespace App\Services\Wms;

use App\Models\ProductLot;
use App\Models\Setting;
use App\Models\WarehouseBin;
use InvalidArgumentException;

/**
 * Generator label ZPL II 4x2" / 4x6" untuk bin dan lot produk (T7C-PR3, #1583).
 *
 * Keamanan (Oracle Amendment #5): semua data dinamis yang masuk ke `^FD...^FS`
 * disanitasi lebih dulu — prefix perintah ZPL `^` dan `~` serta byte kontrol
 * `\x00-\x1F`/`\x7F` dibuang/diganti sehingga nama produk/lot berbahaya tidak
 * dapat menyisipkan perintah seperti `~JA`, `^JUS`, atau `^HY`.
 */
class WmsZplLabelGenerator
{
    public const FORMAT_4X2 = '4x2';

    public const FORMAT_4X6 = '4x6';

    /**
     * @var array<string, array{width: int, length: int}>
     */
    private const DIMENSIONS = [
        self::FORMAT_4X2 => ['width' => 812, 'length' => 406],
        self::FORMAT_4X6 => ['width' => 812, 'length' => 1218],
    ];

    /**
     * @var list<string>
     */
    private const VARIABLE_AIS = [
        '10',
        '21',
        '30',
        '37',
        '90',
        '91',
        '92',
        '93',
        '94',
        '95',
        '96',
        '97',
        '98',
        '99',
    ];

    public function generateBinLabel(WarehouseBin $bin, string $format = self::FORMAT_4X2): string
    {
        $format = $this->normalizeFormat($format);
        $bin->loadMissing(['warehouse', 'zone']);

        $company = $this->companyName();
        $code = $this->sanitize((string) $bin->code);
        $barcode = $this->sanitize((string) (($bin->barcode ?? '') !== '' ? $bin->barcode : $bin->code));
        $warehouse = $this->sanitize((string) ($bin->warehouse->code ?? $bin->warehouse->name));
        $zone = $this->sanitize($bin->zone->code);
        $location = trim($warehouse . ($zone !== '' ? ' / ' . $zone : ''));

        return $this->wrap($format, [
            $this->textField(24, 24, 30, $company),
            $this->textField(24, 64, 26, 'BIN ' . $code),
            $this->barcodeField(24, 108, $this->escapeCode128($barcode)),
            $this->textField(24, 232, 22, $location),
            $this->textField(24, 264, 20, 'HRI ' . $barcode),
        ]);
    }

    public function generateLotLabel(ProductLot $lot, string $format = self::FORMAT_4X6): string
    {
        $format = $this->normalizeFormat($format);
        $lot->loadMissing(['product', 'warehouse']);

        $company = $this->companyName();
        $lotNumber = $this->sanitize((string) $lot->lot_number);
        $product = $lot->product;
        $productCode = $this->sanitize((string) $product->code);
        $productName = $this->sanitize((string) $product->name);
        $warehouse = $this->sanitize((string) ($lot->warehouse->code ?? $lot->warehouse->name));
        $expiryYymmdd = $lot->expiry_date?->format('ymd');
        $gtin = Gs1BarcodeParser::normalizeGtin14((string) $product->code);

        $elements = [];

        if ($gtin !== null) {
            $elements[] = ['ai' => '01', 'value' => $gtin];
        }

        if ($expiryYymmdd !== null) {
            $elements[] = ['ai' => '17', 'value' => $expiryYymmdd];
        }

        if ($lotNumber !== '') {
            $elements[] = ['ai' => '10', 'value' => $lotNumber];
        }

        $gs1Data = $this->buildGs1ZplData($elements);
        $hri = $this->buildHri($elements);
        $barcodeData = $gs1Data !== '' ? $gs1Data : $this->escapeCode128($lotNumber);

        return $this->wrap($format, [
            $this->textField(24, 24, 30, $company),
            $this->textField(24, 64, 26, 'LOT ' . $lotNumber),
            $this->barcodeField(24, 108, $barcodeData),
            $this->textField(24, 232, 22, $hri),
            $this->textField(24, 270, 22, trim($productCode . ' ' . $productName)),
            $this->textField(24, 306, 20, $warehouse),
        ]);
    }

    public function binLabel(WarehouseBin $bin, string $format = self::FORMAT_4X2): string
    {
        return $this->generateBinLabel($bin, $format);
    }

    public function lotLabel(ProductLot $lot, string $format = self::FORMAT_4X6): string
    {
        return $this->generateLotLabel($lot, $format);
    }

    public function generate(WarehouseBin|ProductLot $subject, ?string $format = null): string
    {
        if ($subject instanceof WarehouseBin) {
            return $this->generateBinLabel($subject, $format ?? self::FORMAT_4X2);
        }

        return $this->generateLotLabel($subject, $format ?? self::FORMAT_4X6);
    }

    /**
     * Buang prefix perintah ZPL (`^`, `~`) dan byte kontrol dari nilai dinamis.
     */
    public function sanitize(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/', ' ', $value) ?? '';
        $value = str_replace(['^', '~'], '', $value);
        $value = preg_replace('/\s+/', ' ', $value) ?? '';

        return trim($value);
    }

    private function companyName(): string
    {
        $name = Setting::get('company_name');

        if (! is_string($name) || trim($name) === '') {
            $name = (string) config('app.name', 'ERP');
        }

        return $this->sanitize($name);
    }

    /**
     * @param  list<array{ai: string, value: string}>  $elements
     */
    private function buildGs1ZplData(array $elements): string
    {
        if ($elements === []) {
            return '';
        }

        $data = '>;';
        $lastIndex = count($elements) - 1;

        foreach ($elements as $index => $element) {
            $value = $this->escapeCode128($this->sanitize($element['value']));
            $data .= $element['ai'] . $value;

            if ($index < $lastIndex && in_array($element['ai'], self::VARIABLE_AIS, true)) {
                $data .= '>;';
            }
        }

        return $data;
    }

    /**
     * @param  list<array{ai: string, value: string}>  $elements
     */
    private function buildHri(array $elements): string
    {
        $hri = '';

        foreach ($elements as $element) {
            $hri .= '(' . $element['ai'] . ')' . $this->sanitize($element['value']);
        }

        return $hri;
    }

    private function barcodeField(int $x, int $y, string $data): string
    {
        return "^FO{$x},{$y}^BY2,3,100^BCN,100,N,N,N^FD{$data}^FS";
    }

    private function textField(int $x, int $y, int $size, string $text): string
    {
        $safe = $this->sanitize($text);

        return "^FO{$x},{$y}^A0N,{$size},{$size}^FD{$safe}^FS";
    }

    private function escapeCode128(string $value): string
    {
        return str_replace('>', '>>', $value);
    }

    /**
     * @param  list<string>  $commands
     */
    private function wrap(string $format, array $commands): string
    {
        $dimensions = self::DIMENSIONS[$format];

        return "^XA^PW{$dimensions['width']}^LL{$dimensions['length']}^CI28"
            . implode('', $commands)
            . '^XZ';
    }

    private function normalizeFormat(string $format): string
    {
        $normalized = rtrim(strtolower(trim($format)), '"');

        if (! isset(self::DIMENSIONS[$normalized])) {
            throw new InvalidArgumentException("Unsupported ZPL label format [{$format}].");
        }

        return $normalized;
    }
}
