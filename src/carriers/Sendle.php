<?php
namespace verbb\shippy\carriers;

use Illuminate\Support\Arr;
use verbb\shippy\models\Failure;
use verbb\shippy\models\HttpClient;
use verbb\shippy\models\Label;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\TrackingResponse;

/**
 * @deprecated in 1.5.0. Sendle closed its API in January 2026, so every request returns a configuration failure.
 */
class Sendle extends AbstractCarrier
{
    // Constants
    // =========================================================================

    private const UNAVAILABLE_MESSAGE = 'Sendle closed its API in January 2026. The Sendle carrier is deprecated and will be removed in Shippy 2.';


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Sendle';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF];
    }

    public static function isDomestic(string $countryCode): bool
    {
        return $countryCode === 'AU';
    }
    
    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://track.sendle.com/tracking?ref={$trackingNumber}";
    }


    // Properties
    // =========================================================================

    protected ?string $apiKey = null;
    protected ?string $sendleId = null;


    // Public Methods
    // =========================================================================

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): Sendle
    {
        $this->apiKey = $apiKey;
        return $this;
    }

    public function getSendleId(): ?string
    {
        return $this->sendleId;
    }

    public function setSendleId(?string $sendleId): Sendle
    {
        $this->sendleId = $sendleId;
        return $this;
    }

    public function getRates(Shipment $shipment): ?RateResponse
    {
        return new RateResponse([
            'response' => $this->createUnavailableResponseData(Failure::OPERATION_RATES, self::UNAVAILABLE_MESSAGE),
        ]);
    }

    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        return new TrackingResponse([
            'response' => $this->createUnavailableResponseData(Failure::OPERATION_TRACKING, self::UNAVAILABLE_MESSAGE),
        ]);
    }

    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        return new LabelResponse([
            'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, self::UNAVAILABLE_MESSAGE),
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://api.sendle.com/api/';
        } else {
            $url = 'https://sandbox.sendle.com/api/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'auth' => [$this->sendleId, $this->apiKey],
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $size = Arr::get($labelOptions, 'size');

        return $size ? ['labelSize' => $size] : [];
    }
}
