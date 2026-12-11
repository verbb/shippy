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
    // SP-API sandboxes for North America (US) and Europe (UK, FR, IT, ES), with tokens from Login with Amazon
    'AmazonShipping' => ['https://sandbox.sellingpartnerapi-na.amazon.com/', 'https://sandbox.sellingpartnerapi-eu.amazon.com/', 'https://api.amazon.com/auth/o2/token'],
    // Shipping and Tracking test bed. The Postage Assessment Calculator has no sandbox
    'AustraliaPost' => ['https://digitalapi.auspost.com.au/test/'],
    'CanadaPost' => ['https://ct.soa-gw.canadapost.ca/'],
    // Test host for all three APIs (Coberturas, Cotizador, Envíos), with portal keys
    'Chilexpress' => ['https://testservices.wschilexpress.com/'],
    'CouriersPlease' => ['https://api-test.couriersplease.com.au/'],
    // MyDHL API test environment. Shipment Tracking - Unified has no sandbox
    'DHLExpress' => ['https://express.api.dhl.com/mydhlapi/test/'],
    // API Gateway acceptance host
    'DHLParcelBenelux' => ['https://api-gw-accept.dhlparcel.nl/'],
    // Parcel DE sandbox. Location Finder has no sandbox, so pickup points aren't live tested
    'DHLParcelGermany' => ['https://api-sandbox.dhl.com/parcel/de/shipping/v2/', 'https://api-sandbox.dhl.com/parcel/de/account/auth/ropc/v1/', 'https://api-sandbox.dhl.com/parcel/de/tracking/v0/'],
    // DPD Shipper Webservice stage hosts for DPD Netherlands and DPD Belgium & Luxembourg
    'DPDBenelux' => ['https://wsshippertest.dpd.nl/', 'https://shipperadmintest.dpd.be/'],
    // DPD Cloud Service stage
    'DPDGermany' => ['https://cloud-stage.dpd.com/api/v1/'],
    // e-Econt demo system, with label PDFs from the demo host's export link
    'Econt' => ['https://demo.econt.com/ee/services/', 'https://demo.econt.com/ee/api_export.php'],
    'FedEx' => ['https://apis-sandbox.fedex.com/'],
    'FedExFreight' => ['https://apis-sandbox.fedex.com/'],
    'GLSCanada' => ['https://sandbox-smart4i.gls-canada.com/v1/'],
    // ShipIT-Farm sandbox, with tokens from the same host
    'GLSGroup' => ['https://api-sandbox.gls-group.net/'],
    // Stage, with tokens from the same host. Credentials need an InPost contract
    'InPost' => ['https://stage-api.inpost-group.com/'],
    // API2 (Connect) sandbox, with credentials from the Connect extranet. API1 point search and tracking have no test host
    'MondialRelay' => ['https://connect-api-sandbox.mondialrelay.com/api/'],
    // UAT, with tokens from New Zealand Post's single OAuth server
    'NewZealandPost' => ['https://api.uat.nzpost.co.nz/', 'https://oauth.nzpost.co.nz/as/token.oauth2'],
    // Stage, with a test key issued to a phone number registered in Nova Post's client portal
    'NovaPost' => ['https://api-stage.novapost.pl/'],
    // Developer Portal sandbox
    'PostNord' => ['https://atapi2.postnord.com/'],
    'Purolator' => ['https://shipapi-sandbox.purolator.com/'],
    'TNTAustralia' => ['https://uat.tntexpress.com.au/'],
    // Static rate tables, which make no requests. Colissimo's label, tracking and Point Retrait APIs and Royal Mail's
    // tracking and Click & Drop APIs have no sandbox, so the guard blocks them
    'Colissimo' => [],
    'RoyalMail' => [],
    // Static rate tables, plus the API sandbox for labels, tracking and locations
    'PostNL' => ['https://api-sandbox.postnl.nl/'],
    // Customer Integration Environment
    'UPS' => ['https://wwwcie.ups.com/'],
    // Testing Environment for Mailers. Tracking 3.2 has no test server
    'USPS' => ['https://apis-tem.usps.com/'],
];
