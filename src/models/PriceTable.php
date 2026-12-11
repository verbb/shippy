<?php
namespace verbb\shippy\models;

use verbb\shippy\carriers\CarrierInterface;

use InvalidArgumentException;

/**
 * A merchant's own prices for a carrier, such as negotiated contract prices. Each row prices one service to a set of
 * destination countries up to a maximum weight, and each package in a shipment is priced at the cheapest row that
 * covers it. A carrier with a price table uses it in place of any list prices Shippy ships for that carrier.
 */
class PriceTable extends Model
{
    // Constants
    // =========================================================================

    // Used in a row's countries to match shipments within the origin's country
    public const DOMESTIC = 'domestic';

    public const CSV_HEADERS = ['service', 'countries', 'maxWeight', 'price', 'extraWeightPrice'];


    // Static Methods
    // =========================================================================

    /**
     * Creates a price table from CSV, such as a rate card exported from a spreadsheet. The first line names the
     * columns (`service`, `countries`, `maxWeight`, `price` and the optional `extraWeightPrice`) in any order, and
     * commas, semicolons or tabs can separate them.
     *
     * @throws InvalidArgumentException naming the line of the first invalid row
     */
    public static function fromCsv(string $csv, array $config = []): PriceTable
    {
        $table = new PriceTable($config);

        // Spreadsheets often save UTF-8 with a byte order mark
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        $firstLine = strtok($csv, "\r\n") ?: '';
        $delimiter = self::_detectDelimiter($firstLine);

        $columns = null;
        $lineNumber = 0;

        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $lineNumber++;

            // Skip blank lines, which spreadsheets often leave at the end
            if (implode('', array_map('trim', array_map('strval', $cells))) === '') {
                continue;
            }

            if ($columns === null) {
                $columns = self::_getColumns($cells);

                continue;
            }

            $values = [];

            foreach ($columns as $index => $attribute) {
                $values[$attribute] = trim((string)($cells[$index] ?? ''));
            }

            try {
                $table->addRow($values);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException("Line {$lineNumber}: {$exception->getMessage()}", 0, $exception);
            }
        }

        fclose($stream);

        if ($columns === null) {
            throw new InvalidArgumentException('The price table CSV is empty.');
        }

        return $table;
    }


    // Properties
    // =========================================================================

    protected array $rows = [];
    protected ?string $currency = null;
    protected string $weightUnit = 'kg';


    // Public Methods
    // =========================================================================

    /**
     * @return PriceTableRow[]
     */
    public function getRows(): array
    {
        return $this->rows;
    }

    /**
     * Accepts rows as `PriceTableRow` models or as arrays of their attributes.
     *
     * @throws InvalidArgumentException
     */
    public function setRows(array $rows): PriceTable
    {
        $this->rows = [];

        foreach ($rows as $row) {
            $this->addRow($row);
        }

        return $this;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function addRow(PriceTableRow|array $row): PriceTable
    {
        if (is_array($row)) {
            $row = new PriceTableRow($row);
        }

        $row->validate();

        $this->rows[] = $row;

        return $this;
    }

    public function getCurrency(): ?string
    {
        return $this->currency;
    }

    public function setCurrency(?string $currency): PriceTable
    {
        $this->currency = $currency ? strtoupper(trim($currency)) : null;

        return $this;
    }

    /**
     * The unit of each row's maximum weight, and the unit the extra weight price is charged per. Kilograms by default.
     */
    public function getWeightUnit(): string
    {
        return $this->weightUnit;
    }

    public function setWeightUnit(string $weightUnit): PriceTable
    {
        $this->weightUnit = $weightUnit;

        return $this;
    }

    /**
     * The services the table prices, in the order they first appear.
     */
    public function getServiceCodes(): array
    {
        return array_values(array_unique(array_map(fn(PriceTableRow $row) => $row->getService(), $this->rows)));
    }

    /**
     * The cheapest price for one package of a service, or `null` when no row covers it.
     *
     * @param float $weight The package's weight, in the table's weight unit
     */
    public function getPrice(string $serviceCode, float $weight, string $countryCode, ?string $originCountryCode = null): ?float
    {
        $cheapest = null;

        foreach ($this->rows as $row) {
            if ($row->getService() !== $serviceCode || !$row->matchesDestination($countryCode, $originCountryCode)) {
                continue;
            }

            $price = $row->getPriceForWeight($weight);

            if ($price !== null && ($cheapest === null || $price < $cheapest)) {
                $cheapest = $price;
            }
        }

        return $cheapest;
    }

    /**
     * A rate for a service, adding up the price of each package in the shipment. There's no rate when any package
     * isn't covered, because the service can't carry the whole shipment.
     *
     * @param string|null $currency The currency to use when the table doesn't set one, such as the carrier's own
     */
    public function getRate(Shipment $shipment, CarrierInterface $carrier, string $serviceCode, ?string $currency = null): ?Rate
    {
        $packages = $shipment->getPackages();

        if (!$packages) {
            return null;
        }

        $countryCode = (string)$shipment->getTo()->getCountryCode();
        $originCountryCode = $shipment->getFrom()->getCountryCode() ?: null;
        $total = 0;

        foreach ($packages as $package) {
            $weight = (float)$package->convertTo($this->weightUnit, $package->getDimensionUnit())->getWeight(6);
            $price = $this->getPrice($serviceCode, $weight, $countryCode, $originCountryCode);

            if ($price === null) {
                return null;
            }

            $total += $price;
        }

        return new Rate([
            'carrier' => $carrier,
            'serviceName' => $carrier::getServiceCodes()[$serviceCode] ?? $serviceCode,
            'serviceCode' => $serviceCode,
            // Rounded to drop floating-point noise from adding up prices, keeping currencies with three decimals exact
            'rate' => (string)round($total, 6),
            'currency' => $this->currency ?? $currency,
        ]);
    }

    /**
     * A rate for each service in the table that can carry the shipment.
     *
     * @return Rate[]
     */
    public function getRates(Shipment $shipment, CarrierInterface $carrier, ?string $currency = null): array
    {
        $rates = [];

        foreach ($this->getServiceCodes() as $serviceCode) {
            if ($rate = $this->getRate($shipment, $carrier, $serviceCode, $currency)) {
                $rates[] = $rate;
            }
        }

        return $rates;
    }

    /**
     * The table as CSV, in the format `fromCsv()` reads.
     */
    public function toCsv(string $delimiter = ','): string
    {
        $stream = fopen('php://temp', 'r+');

        fputcsv($stream, self::CSV_HEADERS, $delimiter, '"', '');

        foreach ($this->rows as $row) {
            fputcsv($stream, [
                $row->getService(),
                implode(' ', $row->getCountries()),
                $this->_formatNumber($row->getMaxWeight()),
                $this->_formatNumber($row->getPrice()),
                $row->getExtraWeightPrice() === null ? '' : $this->_formatNumber($row->getExtraWeightPrice()),
            ], $delimiter, '"', '');
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return (string)$csv;
    }


    // Private Methods
    // =========================================================================

    private static function _detectDelimiter(string $line): string
    {
        $counts = [
            ',' => substr_count($line, ','),
            ';' => substr_count($line, ';'),
            "\t" => substr_count($line, "\t"),
        ];

        arsort($counts);

        return (string)array_key_first($counts);
    }

    /**
     * Maps each header cell to a row attribute, matching names without regard to case, spaces or punctuation, so
     * “Max Weight” and “max_weight” both work.
     *
     * @throws InvalidArgumentException
     */
    private static function _getColumns(array $headers): array
    {
        $attributes = [];

        foreach (self::CSV_HEADERS as $attribute) {
            $attributes[strtolower($attribute)] = $attribute;
        }

        // A spreadsheet's “Country” column is the same list
        $attributes['country'] = 'countries';

        $columns = [];

        foreach ($headers as $index => $header) {
            $key = strtolower(preg_replace('/[^a-z]/i', '', (string)$header));

            if (isset($attributes[$key])) {
                $columns[$index] = $attributes[$key];
            }
        }

        $missing = array_diff(['service', 'countries', 'maxWeight', 'price'], $columns);

        if ($missing) {
            throw new InvalidArgumentException('Line 1: the price table CSV needs the ' . implode(', ', $missing) . ' columns.');
        }

        return $columns;
    }

    private function _formatNumber(float $number): string
    {
        // Avoids exponent notation and trailing zeros, such as 0.5 rather than 0.50000
        return rtrim(rtrim(number_format($number, 6, '.', ''), '0'), '.');
    }
}
