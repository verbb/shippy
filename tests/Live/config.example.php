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
