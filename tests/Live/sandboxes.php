<?php
/**
 * The only URLs live tests may call, for each carrier. Every request is checked before it's sent, and one to any
 * other URL fails as a transport error without leaving this machine. That keeps live tests out of production even
 * when an older version run with `--ref` ignores `isProduction`, or a carrier uses a production host for part of
 * its API.
 *
 * A carrier missing here has no sandbox, and is covered by spec tests in `tests/Unit/Spec` instead.
 */

return [
    // Shipping and Tracking test bed. The Postage Assessment Calculator has no sandbox
    'AustraliaPost' => ['https://digitalapi.auspost.com.au/test/'],
    'CanadaPost' => ['https://ct.soa-gw.canadapost.ca/'],
    'CouriersPlease' => ['https://api-test.couriersplease.com.au/'],
    // MyDHL API test environment. Shipment Tracking - Unified has no sandbox
    'DHLExpress' => ['https://express.api.dhl.com/mydhlapi/test/'],
    // DPD Cloud Service stage
    'DPDGermany' => ['https://cloud-stage.dpd.com/api/v1/'],
    'FedEx' => ['https://apis-sandbox.fedex.com/'],
    'FedExFreight' => ['https://apis-sandbox.fedex.com/'],
    // UAT, with tokens from New Zealand Post's single OAuth server
    'NewZealandPost' => ['https://api.uat.nzpost.co.nz/', 'https://oauth.nzpost.co.nz/as/token.oauth2'],
    // Developer Portal sandbox
    'PostNord' => ['https://atapi2.postnord.com/'],
    'TNTAustralia' => ['https://uat.tntexpress.com.au/'],
    // Static rate tables, which make no requests. Royal Mail's tracking and Click & Drop APIs have no sandbox
    'Colissimo' => [],
    'PostNL' => [],
    'RoyalMail' => [],
    // Customer Integration Environment
    'UPS' => ['https://wwwcie.ups.com/'],
    // Testing Environment for Mailers. Tracking 3.2 has no test server
    'USPS' => ['https://apis-tem.usps.com/'],
];
