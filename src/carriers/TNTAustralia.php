<?php
namespace verbb\shippy\carriers;

use DateTime;
use DateTimeZone;
use Exception;
use Illuminate\Support\Arr;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\helpers\Xml;
use verbb\shippy\models\Failure;
use verbb\shippy\models\HttpClient;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\TrackingResponse;
use Throwable;

class TNTAustralia extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'TNT Australia';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    public static function getServiceCodes(): array
    {
        return [
            'EX10' => '10:00 Express',
            'EX12' => '12:00 Express',
            '712' => '9:00 Express',
            '717' => 'Sensitive Express',
            '717B' => 'Sensitive Express',
            '73' => 'Overnight PAYU Satchel',
            '75' => 'Overnight Express',
            '76' => 'Road Express',
            '718' => 'Fashion Express',
            '701' => 'National Same day',
        ];
    }

    public static function supportsTrackingStatus(): bool
    {
        return false;
    }

    public static function supportsLabels(): bool
    {
        return false;
    }


    // Properties
    // =========================================================================

    // TNT's login error, and its broken rule for a collection date that's a weekend or public holiday
    private const ERROR_LOGIN = '004';
    private const BROKEN_RULE_COLLECTION_DATE = '474';

    // Later working days to try when the collection date is a public holiday, enough to get past Easter
    private const COLLECTION_DATE_RETRIES = 2;

    private const TIME_ZONES = [
        'ACT' => 'Australia/Sydney',
        'NSW' => 'Australia/Sydney',
        'NT' => 'Australia/Darwin',
        'QLD' => 'Australia/Brisbane',
        'SA' => 'Australia/Adelaide',
        'TAS' => 'Australia/Hobart',
        'VIC' => 'Australia/Melbourne',
        'WA' => 'Australia/Perth',
    ];

    protected ?string $accountNumber = null;
    protected ?string $username = null;
    protected ?string $password = null;


    // Public Methods
    // =========================================================================

    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): TNTAustralia
    {
        $this->accountNumber = $accountNumber;
        return $this;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): TNTAustralia
    {
        $this->username = $username;
        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): TNTAustralia
    {
        $this->password = $password;
        return $this;
    }

    /**
     * @throws InvalidRequestException
     * @throws Exception
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('accountNumber', 'username', 'password');

        // TNT's Rated Transit Time service only quotes shipments within Australia
        foreach ([$shipment->getFrom()->getCountryCode(), $shipment->getTo()->getCountryCode()] as $countryCode) {
            if ($countryCode && strtoupper($countryCode) !== 'AU') {
                $message = 'TNT Australia only quotes shipments within Australia.';

                return new RateResponse([
                    'response' => [
                        '__errors' => [$message],
                        '__failures' => [
                            $this->createFailure(Failure::OPERATION_RATES, [
                                'category' => Failure::CATEGORY_CONFIGURATION,
                                'message' => $message,
                            ]),
                        ],
                    ],
                    'rates' => [],
                ]);
            }
        }

        // Dates are local to the collection address, as TNT expects
        $now = new DateTime('now', $this->_getTimeZone($shipment->getFrom()->getStateProvince()));
        $shippingDate = $this->_getNextWorkingDate($now);
        $retries = 0;

        // TNT rejects a collection date that's a public holiday in the collection state, so try the next working day
        while (true) {
            $data = $this->_fetchRatedTransitTime($shipment, $shippingDate, $now);

            if ($retries >= self::COLLECTION_DATE_RETRIES || !$this->_hasOnlyBrokenRule($data, self::BROKEN_RULE_COLLECTION_DATE)) {
                break;
            }

            $shippingDate = $this->_getNextWorkingDate($shippingDate);
            $retries++;
        }

        $deliveryTimeZone = $this->_getTimeZone($shipment->getTo()->getStateProvince());
        $rates = [];

        foreach ($this->_toList(Arr::get($data, 'ratedTransitTimeResponse.ratedProducts.ratedProduct')) as $service) {
            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $service,
                'serviceName' => Arr::get($service, 'product.description'),
                'serviceCode' => Arr::get($service, 'product.code'),
                'rate' => Arr::get($service, 'quote.price'),
                'currency' => Arr::get($service, 'quote.@currency'),
                'deliveryDate' => $this->_getDeliveryDate($service, $deliveryTimeZone),
            ]);
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    /**
     * @throws Exception
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        throw new Exception('Not implemented.');
    }

    /**
     * @throws Exception
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        throw new Exception('Not implemented.');
    }

    public function getHttpClient(): HttpClient
    {
        // TNT's Rated Transit Time service (RTT Net), with its UAT environment when production mode is off
        $baseUri = $this->isProduction ? 'https://api.tntexpress.com.au' : 'https://uat.tntexpress.com.au';

        return $this->createHttpClient([
            'base_uri' => $baseUri,
            'headers' => [
                'Content-Type' => 'application/xml',
            ],
        ]);
    }


    // Private Methods
    // =========================================================================

    private function _fetchRatedTransitTime(Shipment $shipment, DateTime $shippingDate, DateTime $now): array
    {
        $payload = [
            'cutOffTimeEnquiry' => [
                'collectionAddress' => [
                    'suburb' => $shipment->getFrom()->getCity(),
                    'postCode' => $shipment->getFrom()->getPostalCode(),
                    'state' => $shipment->getFrom()->getStateProvince(),
                ],
                'deliveryAddress' => [
                    'suburb' => $shipment->getTo()->getCity(),
                    'postCode' => $shipment->getTo()->getPostalCode(),
                    'state' => $shipment->getTo()->getStateProvince(),
                ],
                'shippingDate' => $shippingDate->format('Y-m-d'),
                'userCurrentLocalDateTime' => $now->format('Y-m-d\TH:i:s'),
                'dangerousGoods' => [
                    'dangerous' => false,
                ],
                'packageLines' => [
                    '@packageType' => 'N',
                ],
            ],
            'termsOfPayment' => [
                'senderAccount' => $this->accountNumber,
                'payer' => 'S',
            ],
        ];

        foreach ($shipment->getPackages() as $package) {
            $payload['cutOffTimeEnquiry']['packageLines']['packageLine'][] = [
                'numberOfPackages' => 1,
                // TNT only accepts whole centimetres, so dimensions are rounded up
                'dimensions' => [
                    '@unit' => self::getDimensionUnit($shipment),
                    'length' => $this->_roundUp($package->getLength()),
                    'width' => $this->_roundUp($package->getWidth()),
                    'height' => $this->_roundUp($package->getHeight()),
                ],
                'weight' => [
                    '@unit' => self::getWeightUnit($shipment),
                    'weight' => $package->getWeight(3),
                ],
            ];
        }

        $xml = Xml::encode([
            '@xmlns' => 'http://www.tntexpress.com.au',
            'ratedTransitTimeEnquiry' => $payload,
        ], [
            'xml_root_node_name' => 'enquiry',
        ]);

        $request = new Request([
            'endpoint' => 'Rttnet/inputRequest.aspx',
            'payload' => [
                'form_params' => [
                    'Username' => $this->username,
                    'Password' => $this->password,
                    // RTT Net expects the XML URL-encoded before it's form-encoded, and returns a server error otherwise
                    'XMLRequest' => urlencode($xml),
                ],
            ],
        ]);

        return $this->fetchRates($request, function(Response $response) {
            return $this->_addCarrierErrors($response->xml());
        });
    }

    /**
     * TNT reports problems with HTTP 200, as an `error` for a request it can't process, or as broken rules
     * explaining why no products could be quoted. The status code says nothing about them, so it isn't recorded.
     */
    private function _addCarrierErrors(array $data): array
    {
        $messages = $this->_toList(Arr::get($data, 'error'));

        // Some broken rules, such as a delivery date pushed back by a weekend, are notes alongside the rates
        if (!$this->_toList(Arr::get($data, 'ratedTransitTimeResponse.ratedProducts.ratedProduct'))) {
            $messages = array_merge($messages, $this->_toList(Arr::get($data, 'ratedTransitTimeResponse.brokenRules.brokenRule')));
        }

        foreach ($messages as $message) {
            $code = trim((string)Arr::get($message, 'code'));
            $description = trim((string)preg_replace('/\s+/', ' ', (string)Arr::get($message, 'description')));

            if ($description === '') {
                continue;
            }

            $error = implode(': ', array_filter([$code, $description], fn($value) => $value !== ''));

            $data['__errors'][] = $error;

            $data['__failures'][] = $this->createFailure(Failure::OPERATION_RATES, [
                'category' => $code === self::ERROR_LOGIN ? Failure::CATEGORY_AUTHENTICATION : Failure::CATEGORY_CARRIER,
                'code' => $code !== '' ? $code : null,
                'message' => $error,
            ]);
        }

        return $data;
    }

    private function _hasOnlyBrokenRule(array $data, string $code): bool
    {
        $codes = array_map(fn($rule) => trim((string)Arr::get($rule, 'code')), $this->_toList(Arr::get($data, 'ratedTransitTimeResponse.brokenRules.brokenRule')));

        return $codes && array_unique($codes) === [$code] && !$this->_toList(Arr::get($data, 'ratedTransitTimeResponse.ratedProducts.ratedProduct'));
    }

    private function _getDeliveryDate(array $service, DateTimeZone $timeZone): ?DateTime
    {
        $date = Arr::get($service, 'estimatedDeliveryDateTime');

        if (!is_string($date) || $date === '') {
            return null;
        }

        try {
            return new DateTime($date, $timeZone);
        } catch (Throwable) {
            return null;
        }
    }

    private function _getTimeZone(?string $state): DateTimeZone
    {
        return new DateTimeZone(self::TIME_ZONES[strtoupper(trim((string)$state))] ?? 'Australia/Sydney');
    }

    /**
     * The working day after a date, skipping weekends and TNT's Christmas to New Year and Australia Day closures.
     */
    private function _getNextWorkingDate(DateTime $from): DateTime
    {
        $holidays = ['12-25', '12-26', '12-27', '12-28', '12-29', '12-30', '12-31', '01-01', '01-02', '01-03', '01-04', '01-05', '01-26'];

        $date = clone $from;

        do {
            $date->modify('+1 day');
        } while ($date->format('N') > 5 || in_array($date->format('m-d'), $holidays, true));

        return $date;
    }

    private function _roundUp(string $value): int
    {
        return max(1, (int)ceil((float)$value));
    }

    /**
     * XML elements that can repeat are decoded as a single item when there's only one.
     */
    private function _toList(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            return [];
        }

        return Arr::isAssoc($value) ? [$value] : $value;
    }
}
