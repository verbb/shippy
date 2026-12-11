<?php
/**
 * Copy this file to your private live-test folder as `config.php`, beside a `.env` file holding the credentials.
 * `$env('NAME')` reads `.env` (or the environment) and gives null when a value isn't set, so a profile without
 * credentials is skipped and says which settings are missing.
 *
 * Each carrier has one or more profiles. A profile sets:
 *   mode            sandbox or production
 *   settings        the carrier's settings, as you'd pass them to its constructor
 *   from            the origin address key from scenarios.php (defaults to the carrier's home country)
 *   scenarios       scenario globs or groups from scenarios.php (defaults to `core`)
 *   trackingNumbers tracking numbers to look up
 *   labels          serviceCode, scenarios, limit and options for labels. Set `safe` to false for any sandbox
 *                   that bills real labels, so they're only created with --allow-billable-labels
 *   required        the settings that must have values (defaults to every string setting)
 */

return static fn(callable $env) => [
    'AustraliaPost' => [
        // Postage Assessment Calculator. It has no sandbox, and quotes are free
        'pac' => [
            'mode' => 'production',
            'settings' => [
                'apiKey' => $env('AUSTRALIA_POST_PAC_API_KEY'),
            ],
        ],
        // Shipping and Tracking test environment
        'st-test' => [
            'mode' => 'sandbox',
            'settings' => [
                'apiKey' => $env('AUSTRALIA_POST_ST_API_KEY'),
                'password' => $env('AUSTRALIA_POST_ST_PASSWORD'),
                'accountNumber' => $env('AUSTRALIA_POST_ST_ACCOUNT_NUMBER'),
            ],
            'trackingNumbers' => array_filter([$env('AUSTRALIA_POST_ST_TRACKING_NUMBER')]),
            'labels' => [
                'serviceCode' => '3D55',
            ],
        ],
    ],

    'USPS' => [
        'sandbox' => [
            'mode' => 'sandbox',
            'settings' => [
                'clientId' => $env('USPS_SANDBOX_CLIENT_ID'),
                'clientSecret' => $env('USPS_SANDBOX_CLIENT_SECRET'),
            ],
        ],
    ],

    'AmazonShipping' => [
        // SP-API sandbox, with a self-authorised private app. Sandbox service IDs can differ from production, so take
        // the label service code from a sandbox rates run first
        'us-sandbox' => [
            'mode' => 'sandbox',
            'settings' => [
                'clientId' => $env('AMAZON_SHIPPING_CLIENT_ID'),
                'clientSecret' => $env('AMAZON_SHIPPING_CLIENT_SECRET'),
                'refreshToken' => $env('AMAZON_SHIPPING_REFRESH_TOKEN'),
                'shippingBusinessId' => 'AmazonShipping_US',
            ],
            'from' => 'us-new-york',
            'scenarios' => ['domestic-*-small', 'domestic-*-two-parcels'],
            'trackingNumbers' => array_filter([$env('AMAZON_SHIPPING_US_TRACKING_NUMBER')]),
            'labels' => ['serviceCode' => 'std-us-swa-mfn'],
        ],
        'uk-sandbox' => [
            'mode' => 'sandbox',
            'settings' => [
                'clientId' => $env('AMAZON_SHIPPING_CLIENT_ID'),
                'clientSecret' => $env('AMAZON_SHIPPING_CLIENT_SECRET'),
                'refreshToken' => $env('AMAZON_SHIPPING_REFRESH_TOKEN'),
                'shippingBusinessId' => 'AmazonShipping_UK',
            ],
            'from' => 'gb-london',
            'scenarios' => ['domestic-*-small'],
            'trackingNumbers' => array_filter([$env('AMAZON_SHIPPING_UK_TRACKING_NUMBER')]),
            'labels' => ['serviceCode' => 'SWA-UK-PREM'],
        ],
    ],

    'DHLParcelGermany' => [
        // Parcel DE sandbox, with DHL's published shared sandbox user and an app from the DHL Developer Portal. Rates need
        // a price table
        'sandbox' => [
            'mode' => 'sandbox',
            'settings' => [
                'apiKey' => $env('DHL_PARCEL_GERMANY_SANDBOX_API_KEY'),
                'apiSecret' => $env('DHL_PARCEL_GERMANY_SANDBOX_API_SECRET'),
                'username' => 'user-valid',
                'password' => $env('DHL_PARCEL_GERMANY_SANDBOX_PASSWORD'),
                'accountNumber' => '3333333333',
                'participation' => '02',
                'trackingUsername' => $env('DHL_PARCEL_GERMANY_SANDBOX_TRACKING_USERNAME'),
                'trackingPassword' => $env('DHL_PARCEL_GERMANY_SANDBOX_TRACKING_PASSWORD'),
            ],
            'trackingNumbers' => array_filter([$env('DHL_PARCEL_GERMANY_SANDBOX_TRACKING_NUMBER')]),
            'labels' => ['serviceCode' => 'V01PAK'],
        ],
    ],

    'DPDGermany' => [
        // DPD Cloud Service stage, with credentials from a DPD developer sign-up. Rates need a price table
        'sandbox' => [
            'mode' => 'sandbox',
            'settings' => [
                'partnerName' => $env('DPD_GERMANY_SANDBOX_PARTNER_NAME'),
                'partnerToken' => $env('DPD_GERMANY_SANDBOX_PARTNER_TOKEN'),
                'cloudUserId' => $env('DPD_GERMANY_SANDBOX_CLOUD_USER_ID'),
                'userToken' => $env('DPD_GERMANY_SANDBOX_USER_TOKEN'),
            ],
            'trackingNumbers' => array_filter([$env('DPD_GERMANY_SANDBOX_TRACKING_NUMBER')]),
            'labels' => ['serviceCode' => 'Classic'],
        ],
    ],

    'Chilexpress' => [
        // Chilexpress's test host, with portal keys and the test customer card and RUT its API reference publishes
        'test' => [
            'mode' => 'sandbox',
            'settings' => [
                'coverageApiKey' => $env('CHILEXPRESS_COVERAGE_API_KEY'),
                'ratesApiKey' => $env('CHILEXPRESS_RATES_API_KEY'),
                'shipmentsApiKey' => $env('CHILEXPRESS_SHIPMENTS_API_KEY'),
                'customerCardNumber' => '18578680',
                'rut' => '96756430',
            ],
            'scenarios' => ['domestic-*-small', 'domestic-*-two-parcels', 'domestic-*-heavy'],
            'trackingNumbers' => array_filter(explode(',', (string)$env('CHILEXPRESS_TEST_TRACKING_NUMBERS'))),
            'labels' => ['serviceCode' => '3', 'limit' => 2, 'scenarios' => ['domestic-*-small', 'domestic-*-two-parcels'], 'options' => ['reference' => 'SHIPPY-LIVE']],
        ],
    ],

    'Econt' => [
        // e-Econt demo system, with the demo login Econt publishes on its services page
        'demo' => [
            'mode' => 'sandbox',
            'settings' => [
                'username' => 'iasp-dev',
                'password' => '1Asp-dev',
            ],
            'scenarios' => ['domestic-*-small', 'domestic-*-two-parcels', 'domestic-*-heavy'],
            'trackingNumbers' => array_filter(explode(',', (string)$env('ECONT_DEMO_TRACKING_NUMBERS'))),
            'labels' => ['serviceCode' => 'door', 'limit' => 2, 'scenarios' => ['domestic-*-small', 'domestic-*-two-parcels']],
        ],
        // A label to an office in Ruse, from Econt's demo offices
        'demo-office' => [
            'mode' => 'sandbox',
            'settings' => [
                'username' => 'iasp-dev',
                'password' => '1Asp-dev',
            ],
            'scenarios' => ['domestic-bg-ruse-small'],
            'labels' => ['serviceCode' => 'office', 'limit' => 1, 'options' => ['pickupPoint' => '7020']],
        ],
    ],

    'GLSCanada' => [
        // Smart4Integration sandbox. Rates and tracking need only a login, and labels need a linked billing account
        'sandbox' => [
            'mode' => 'sandbox',
            'settings' => [
                'username' => $env('GLS_CANADA_SANDBOX_USERNAME'),
                'password' => $env('GLS_CANADA_SANDBOX_PASSWORD'),
                'billingAccount' => $env('GLS_CANADA_BILLING_ACCOUNT'),
            ],
            'required' => ['username', 'password'],
            'scenarios' => ['domestic-*', 'intl-us-*'],
            'trackingNumbers' => array_filter(explode(',', (string)$env('GLS_CANADA_TRACKING_NUMBERS'))),
            'labels' => ['serviceCode' => 'GRD'],
        ],
    ],

    'InPost' => [
        // InPost Global stage, with credentials InPost issues to contract customers. Rates need a price table
        'stage' => [
            'mode' => 'sandbox',
            'settings' => [
                'clientId' => $env('INPOST_STAGE_CLIENT_ID'),
                'clientSecret' => $env('INPOST_STAGE_CLIENT_SECRET'),
                'organizationId' => $env('INPOST_STAGE_ORGANIZATION_ID'),
                'sendingMethod' => 'ANY_POINT',
                'priceTable' => ['rows' => [
                    ['service' => 'pickup-point', 'countries' => 'domestic', 'maxWeight' => 25, 'price' => 16.51],
                    ['service' => 'courier', 'countries' => 'domestic', 'maxWeight' => 25, 'price' => 22.00],
                ]],
            ],
            'trackingNumbers' => array_filter([$env('INPOST_STAGE_TRACKING_NUMBER')]),
            'labels' => ['serviceCode' => 'courier'],
        ],
    ],

    'MondialRelay' => [
        // API2 (Connect) sandbox for labels only. Point search and tracking use API1, which has no test host
        'sandbox' => [
            'mode' => 'sandbox',
            'settings' => [
                'apiLogin' => $env('MONDIAL_RELAY_SANDBOX_API_LOGIN'),
                'apiPassword' => $env('MONDIAL_RELAY_SANDBOX_API_PASSWORD'),
                'customerId' => $env('MONDIAL_RELAY_SANDBOX_CUSTOMER_ID'),
                'priceTable' => ['rows' => [['service' => 'home-delivery', 'countries' => 'domestic', 'maxWeight' => 30, 'price' => 9.9]]],
            ],
            'required' => ['apiLogin', 'apiPassword', 'customerId'],
            'labels' => ['serviceCode' => 'home-delivery'],
        ],
    ],

    'NovaPost' => [
        // Nova Post EU stage. The test key comes from POST /test-api-keys with a phone number registered in the client portal
        'stage' => [
            'mode' => 'sandbox',
            'settings' => [
                'apiKey' => $env('NOVA_POST_STAGE_API_KEY'),
            ],
            'scenarios' => ['domestic-*-small', 'domestic-*-two-parcels', 'intl-cz-*-small', 'intl-de-*-small'],
            'trackingNumbers' => array_filter([$env('NOVA_POST_STAGE_TRACKING_NUMBER')]),
            'labels' => ['serviceCode' => 'address'],
        ],
        // Labels to a branch or locker need a stage division ID from a pickup point lookup
        'stage-division' => [
            'mode' => 'sandbox',
            'settings' => [
                'apiKey' => $env('NOVA_POST_STAGE_API_KEY'),
            ],
            'scenarios' => ['domestic-*-small'],
            'labels' => ['serviceCode' => 'division', 'options' => ['pickupPoint' => $env('NOVA_POST_STAGE_DIVISION_ID')]],
        ],
    ],

    'PostNord' => [
        // Developer Portal sandbox. Tracking and service points need only the key
        'sandbox' => [
            'mode' => 'sandbox',
            'settings' => [
                'apiKey' => $env('POSTNORD_SANDBOX_API_KEY'),
                'customerNumber' => $env('POSTNORD_SANDBOX_CUSTOMER_NUMBER') ?? '1111111111',
                'applicationId' => $env('POSTNORD_SANDBOX_APPLICATION_ID') ?? '1438',
                'priceTable' => ['rows' => [['service' => '19', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 79]]],
            ],
            'required' => ['apiKey'],
            'trackingNumbers' => array_filter([$env('POSTNORD_SANDBOX_TRACKING_NUMBER')]),
            'labels' => ['serviceCode' => '19'],
        ],
    ],

    // Static carriers need no credentials
    'RoyalMail' => [
        'online' => ['settings' => ['ratesType' => 'online']],
    ],
    'PostNL' => [
        'default' => [],
    ],
    'Colissimo' => [
        'default' => [],
    ],
];
