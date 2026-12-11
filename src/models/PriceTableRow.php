<?php
namespace verbb\shippy\models;

use InvalidArgumentException;

/**
 * One row of a price table, pricing a service to a set of destination countries up to a maximum weight.
 */
class PriceTableRow extends Model
{
    // Static Methods
    // =========================================================================

    /**
     * Splits a list of country codes, such as `DE, AT FR` or `domestic;BE`, on commas, semicolons, pipes or spaces.
     */
    public static function parseCountries(string|array $countries): array
    {
        if (is_string($countries)) {
            $countries = preg_split('/[\s,;|]+/', $countries, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $codes = [];

        foreach ($countries as $country) {
            $country = trim((string)$country);

            if ($country === '') {
                continue;
            }

            // The domestic shortcut is kept lowercase, so it can't be mistaken for a country code
            $codes[] = strtolower($country) === PriceTable::DOMESTIC ? PriceTable::DOMESTIC : strtoupper($country);
        }

        return array_values(array_unique($codes));
    }


    // Properties
    // =========================================================================

    protected string $service = '';
    protected array $countries = [];
    protected float $maxWeight = 0;
    protected float $price = 0;
    protected ?float $extraWeightPrice = null;


    // Public Methods
    // =========================================================================

    public function getService(): string
    {
        return $this->service;
    }

    public function setService(string $service): PriceTableRow
    {
        $this->service = trim($service);

        return $this;
    }

    public function getCountries(): array
    {
        return $this->countries;
    }

    public function setCountries(string|array $countries): PriceTableRow
    {
        $this->countries = self::parseCountries($countries);

        return $this;
    }

    public function getMaxWeight(): float
    {
        return $this->maxWeight;
    }

    public function setMaxWeight(float|int|string $maxWeight): PriceTableRow
    {
        $this->maxWeight = $this->_toNumber('maxWeight', $maxWeight);

        return $this;
    }

    public function getPrice(): float
    {
        return $this->price;
    }

    public function setPrice(float|int|string $price): PriceTableRow
    {
        $this->price = $this->_toNumber('price', $price);

        return $this;
    }

    public function getExtraWeightPrice(): ?float
    {
        return $this->extraWeightPrice;
    }

    public function setExtraWeightPrice(float|int|string|null $extraWeightPrice): PriceTableRow
    {
        $this->extraWeightPrice = $extraWeightPrice === null || $extraWeightPrice === '' ? null : $this->_toNumber('extraWeightPrice', $extraWeightPrice);

        return $this;
    }

    /**
     * Whether the row covers a destination. The domestic shortcut matches when the destination is the origin's country.
     */
    public function matchesDestination(string $countryCode, ?string $originCountryCode = null): bool
    {
        $countryCode = strtoupper($countryCode);

        if (in_array($countryCode, $this->countries, true)) {
            return true;
        }

        return $originCountryCode !== null && in_array(PriceTable::DOMESTIC, $this->countries, true) && strtoupper($originCountryCode) === $countryCode;
    }

    /**
     * The row's price for a package weight, in the table's weight unit, or `null` when the row doesn't cover it.
     * Above the maximum weight, each started unit of weight adds the extra weight price, when the row has one.
     */
    public function getPriceForWeight(float $weight): ?float
    {
        if ($weight <= $this->maxWeight) {
            return $this->price;
        }

        if ($this->extraWeightPrice === null) {
            return null;
        }

        // Rounded first, so floating-point noise such as 2.0000000001 doesn't charge a whole extra unit
        $extraUnits = ceil(round($weight - $this->maxWeight, 6));

        return $this->price + ($extraUnits * $this->extraWeightPrice);
    }

    /**
     * Checks that the row can price anything, naming the problem otherwise.
     *
     * @throws InvalidArgumentException
     */
    public function validate(): void
    {
        if ($this->service === '') {
            throw new InvalidArgumentException('A price table row needs a service.');
        }

        if (!$this->countries) {
            throw new InvalidArgumentException("The price table row for “{$this->service}” needs at least one destination country.");
        }

        foreach ($this->countries as $country) {
            if ($country !== PriceTable::DOMESTIC && !preg_match('/^[A-Z]{2}$/', $country)) {
                throw new InvalidArgumentException("“{$country}” isn’t a two-letter country code or “" . PriceTable::DOMESTIC . '”.');
            }
        }

        if ($this->maxWeight <= 0) {
            throw new InvalidArgumentException("The price table row for “{$this->service}” needs a maximum weight above zero.");
        }

        if ($this->price < 0 || ($this->extraWeightPrice !== null && $this->extraWeightPrice < 0)) {
            throw new InvalidArgumentException("The price table row for “{$this->service}” can’t have a negative price.");
        }
    }


    // Private Methods
    // =========================================================================

    /**
     * Reads a number, accepting a decimal comma (`12,50`) as spreadsheets in many countries export them.
     *
     * @throws InvalidArgumentException
     */
    private function _toNumber(string $name, float|int|string $value): float
    {
        if (is_string($value)) {
            $value = trim($value);

            if (preg_match('/^-?\d+,\d+$/', $value)) {
                $value = str_replace(',', '.', $value);
            }

            if (!is_numeric($value)) {
                throw new InvalidArgumentException("The price table’s {$name} must be a number, “{$value}” given.");
            }
        }

        return (float)$value;
    }
}
