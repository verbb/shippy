<?php
/**
 * Shared addresses, package sets and scenario groups for live tests. Addresses are public landmarks, so recordings
 * hold no personal details.
 *
 * Scenarios are generated as `domestic-{destination}-{packages}` for destinations in the origin's country, and
 * `intl-{destination}-{packages}` for the rest. A profile picks them with globs or a group name.
 */

$contact = fn(string $phone) => [
    'firstName' => 'Shippy',
    'lastName' => 'Test',
    'companyName' => 'Shippy Live Test',
    'email' => 'live-test@example.com',
    'phone' => $phone,
];

return [
    'addresses' => [
        'au-melbourne' => $contact('0390000000') + ['street1' => '250 Elizabeth Street', 'city' => 'Melbourne', 'stateProvince' => 'VIC', 'postalCode' => '3000', 'countryCode' => 'AU'],
        'au-sydney' => $contact('0290000000') + ['street1' => '1 Martin Place', 'city' => 'Sydney', 'stateProvince' => 'NSW', 'postalCode' => '2000', 'countryCode' => 'AU'],
        'au-darwin' => $contact('0890000000') + ['street1' => '19 Smith Street', 'city' => 'Darwin', 'stateProvince' => 'NT', 'postalCode' => '0800', 'countryCode' => 'AU'],
        'au-hobart' => $contact('0360000000') + ['street1' => '16 Elizabeth Street', 'city' => 'Hobart', 'stateProvince' => 'TAS', 'postalCode' => '7000', 'countryCode' => 'AU'],
        'nz-auckland' => $contact('093000000') + ['street1' => '1 Queen Street', 'city' => 'Auckland', 'stateProvince' => 'AUK', 'postalCode' => '1010', 'countryCode' => 'NZ'],
        'nz-christchurch' => $contact('033000000') + ['street1' => '100 Cathedral Square', 'city' => 'Christchurch', 'stateProvince' => 'CAN', 'postalCode' => '8011', 'countryCode' => 'NZ'],
        'us-new-york' => $contact('2125550100') + ['street1' => '350 5th Avenue', 'city' => 'New York', 'stateProvince' => 'NY', 'postalCode' => '10118', 'countryCode' => 'US'],
        'us-los-angeles' => $contact('2135550100') + ['street1' => '200 N Spring Street', 'city' => 'Los Angeles', 'stateProvince' => 'CA', 'postalCode' => '90012', 'countryCode' => 'US'],
        // FedEx Freight's published LTL test shipper address
        'us-harrison' => $contact('8705550100') + ['street1' => '1202 Chalet Ln', 'city' => 'Harrison', 'stateProvince' => 'AR', 'postalCode' => '72601', 'countryCode' => 'US'],
        'us-honolulu' => $contact('8085550100') + ['street1' => '415 S Beretania Street', 'city' => 'Honolulu', 'stateProvince' => 'HI', 'postalCode' => '96813', 'countryCode' => 'US'],
        'ca-toronto' => $contact('4165550100') + ['street1' => '100 Queen Street West', 'city' => 'Toronto', 'stateProvince' => 'ON', 'postalCode' => 'M5H 2N2', 'countryCode' => 'CA'],
        'ca-vancouver' => $contact('6045550100') + ['street1' => '453 West 12th Avenue', 'city' => 'Vancouver', 'stateProvince' => 'BC', 'postalCode' => 'V5Y 1V4', 'countryCode' => 'CA'],
        'gb-london' => $contact('02070000000') + ['street1' => 'Trafalgar Square', 'city' => 'London', 'postalCode' => 'WC2N 5DN', 'countryCode' => 'GB'],
        'gb-edinburgh' => $contact('01310000000') + ['street1' => '253 High Street', 'city' => 'Edinburgh', 'postalCode' => 'EH1 1YJ', 'countryCode' => 'GB'],
        'de-berlin' => $contact('0300000000') + ['street1' => 'Pariser Platz 1', 'city' => 'Berlin', 'postalCode' => '10117', 'countryCode' => 'DE'],
        'de-hamburg' => $contact('0400000000') + ['street1' => 'Rathausmarkt 1', 'city' => 'Hamburg', 'postalCode' => '20095', 'countryCode' => 'DE'],
        'fr-paris' => $contact('0100000000') + ['street1' => '5 Rue de Lobau', 'city' => 'Paris', 'postalCode' => '75004', 'countryCode' => 'FR'],
        'fr-lyon' => $contact('0400000000') + ['street1' => '1 Place de la Comédie', 'city' => 'Lyon', 'postalCode' => '69001', 'countryCode' => 'FR'],
        'nl-amsterdam' => $contact('0200000000') + ['street1' => 'Dam 1', 'city' => 'Amsterdam', 'postalCode' => '1012 JS', 'countryCode' => 'NL'],
        'nl-rotterdam' => $contact('0100000000') + ['street1' => 'Coolsingel 40', 'city' => 'Rotterdam', 'postalCode' => '3011 AD', 'countryCode' => 'NL'],
        'no-oslo' => $contact('22000000') + ['street1' => 'Karl Johans gate 22', 'city' => 'Oslo', 'postalCode' => '0026', 'countryCode' => 'NO'],
        'pl-warsaw' => $contact('221234567') + ['street1' => 'Plac Zamkowy 4', 'city' => 'Warszawa', 'postalCode' => '00-277', 'countryCode' => 'PL'],
        'pl-krakow' => $contact('121234567') + ['street1' => 'Rynek Główny 1', 'city' => 'Kraków', 'postalCode' => '31-042', 'countryCode' => 'PL'],
        'se-stockholm' => $contact('0812345678') + ['street1' => 'Hantverkargatan 1', 'city' => 'Stockholm', 'postalCode' => '11221', 'countryCode' => 'SE'],
        'se-goteborg' => $contact('0312345678') + ['street1' => 'Götaplatsen 6', 'city' => 'Göteborg', 'postalCode' => '41256', 'countryCode' => 'SE'],
        'dk-copenhagen' => $contact('33000000') + ['street1' => 'Rådhuspladsen 1', 'city' => 'København V', 'postalCode' => '1550', 'countryCode' => 'DK'],
        'no-bergen' => $contact('55000000') + ['street1' => 'Rådhusgaten 10', 'city' => 'Bergen', 'postalCode' => '5014', 'countryCode' => 'NO'],
        'ch-zurich' => $contact('0440000000') + ['street1' => 'Stadthausquai 17', 'city' => 'Zürich', 'postalCode' => '8001', 'countryCode' => 'CH'],
        'ie-dublin' => $contact('0100000000') + ['street1' => 'Dame Street', 'city' => 'Dublin', 'postalCode' => 'D02 X285', 'countryCode' => 'IE'],
        'gr-athens' => $contact('2100000000') + ['street1' => 'Vasilissis Sofias 2', 'city' => 'Athens', 'postalCode' => '10557', 'countryCode' => 'GR'],
        'jp-tokyo' => $contact('0300000000') + ['street1' => '2-8-1 Nishishinjuku', 'city' => 'Shinjuku-ku, Tokyo', 'postalCode' => '163-8001', 'countryCode' => 'JP'],
        'za-cape-town' => $contact('0210000000') + ['street1' => '12 Hertzog Boulevard', 'city' => 'Cape Town', 'stateProvince' => 'WC', 'postalCode' => '8001', 'countryCode' => 'ZA'],
        'be-brussels' => $contact('020000000') + ['street1' => 'Rue de la Loi 16', 'city' => 'Bruxelles', 'postalCode' => '1000', 'countryCode' => 'BE'],
        'cz-prague' => $contact('224000000') + ['street1' => 'Staroměstské náměstí 1', 'city' => 'Praha', 'postalCode' => '110 00', 'countryCode' => 'CZ'],
        'bg-sofia' => $contact('0888000000') + ['street1' => 'бул. Витоша 1', 'city' => 'София', 'postalCode' => '1000', 'countryCode' => 'BG'],
        'cl-santiago' => $contact('+56226000000') + ['street1' => "Avenida Libertador Bernardo O'Higgins 651", 'city' => 'Santiago', 'stateProvince' => 'RM', 'postalCode' => '8320000', 'countryCode' => 'CL'],
        'cl-providencia' => $contact('+56226000001') + ['street1' => 'Avenida Andrés Bello 2425', 'city' => 'Providencia', 'stateProvince' => 'RM', 'postalCode' => '7510689', 'countryCode' => 'CL'],
        'cl-valparaiso' => $contact('+56322000000') + ['street1' => 'Plaza Sotomayor 592', 'city' => 'Valparaíso', 'stateProvince' => 'VS', 'postalCode' => '2340000', 'countryCode' => 'CL'],
        'cl-punta-arenas' => $contact('+56612000000') + ['street1' => 'Plaza Muñoz Gamero 1', 'city' => 'Punta Arenas', 'stateProvince' => 'MA', 'postalCode' => '6200000', 'countryCode' => 'CL'],
        'bg-ruse' => $contact('0888000001') + ['street1' => 'пл. Свобода 6', 'city' => 'Русе', 'postalCode' => '7000', 'countryCode' => 'BG'],
    ],

    // Used when a profile doesn't name its own origin
    'origins' => [
        'AmazonShipping' => 'us-new-york',
        'Aramex' => 'au-melbourne',
        'AramexAustralia' => 'au-melbourne',
        'AramexNewZealand' => 'nz-auckland',
        'AustraliaPost' => 'au-melbourne',
        'Bpost' => 'be-brussels',
        'Bring' => 'no-oslo',
        'CanadaPost' => 'ca-toronto',
        'Chilexpress' => 'cl-santiago',
        'Chronopost' => 'fr-paris',
        'Colissimo' => 'fr-paris',
        'CouriersPlease' => 'au-melbourne',
        'DHLExpress' => 'au-melbourne',
        'DHLParcelBenelux' => 'nl-amsterdam',
        'DHLParcelGermany' => 'de-berlin',
        'DPDBenelux' => 'nl-amsterdam',
        'DPDGermany' => 'de-berlin',
        'Econt' => 'bg-sofia',
        'Fastway' => 'au-melbourne',
        'FedEx' => 'us-new-york',
        'FedExFreight' => 'us-new-york',
        'GLSCanada' => 'ca-toronto',
        'GLSGroup' => 'de-berlin',
        'InPost' => 'pl-warsaw',
        'MondialRelay' => 'fr-paris',
        'Interparcel' => 'au-melbourne',
        'NewZealandPost' => 'nz-auckland',
        'NovaPost' => 'pl-warsaw',
        'Packeta' => 'cz-prague',
        'PostNL' => 'nl-amsterdam',
        'PostNord' => 'se-stockholm',
        'Purolator' => 'ca-toronto',
        'RoyalMail' => 'gb-london',
        'Sendle' => 'au-melbourne',
        'TNTAustralia' => 'au-melbourne',
        'UPS' => 'us-new-york',
        'UPSFreight' => 'us-new-york',
        'USPS' => 'us-new-york',
    ],

    'currencies' => [
        'AU' => 'AUD', 'NZ' => 'NZD', 'US' => 'USD', 'CA' => 'CAD', 'GB' => 'GBP', 'NL' => 'EUR', 'FR' => 'EUR', 'DE' => 'EUR', 'NO' => 'NOK', 'SE' => 'SEK', 'DK' => 'DKK', 'FI' => 'EUR', 'PL' => 'PLN', 'BG' => 'EUR', 'CL' => 'CLP', 'BE' => 'EUR', 'CZ' => 'CZK',
    ],

    'packages' => [
        'letter' => [['weight' => '0.05', 'length' => '22', 'width' => '11', 'height' => '0.5', 'price' => '10']],
        'small' => [['weight' => '0.5', 'length' => '20', 'width' => '15', 'height' => '5', 'price' => '25']],
        'medium' => [['weight' => '2', 'length' => '30', 'width' => '20', 'height' => '15', 'price' => '60']],
        'heavy' => [['weight' => '18', 'length' => '50', 'width' => '40', 'height' => '40', 'price' => '150']],
        'two-parcels' => [
            ['weight' => '3', 'length' => '30', 'width' => '30', 'height' => '20', 'price' => '40'],
            ['weight' => '3', 'length' => '30', 'width' => '30', 'height' => '20', 'price' => '40'],
        ],
        'oversize' => [['weight' => '30', 'length' => '120', 'width' => '60', 'height' => '60', 'price' => '200']],
        // Freight carriers only quote pallets. Not in any group, so parcel carriers never quote them
        'pallet' => [['weight' => '250', 'length' => '120', 'width' => '100', 'height' => '120', 'price' => '1500']],
        // A small parcel with a description of its contents, for carriers whose international labels need one.
        // Not in any group, so a profile picks it by name, such as `intl-gb-goods`
        'goods' => [['weight' => '0.5', 'length' => '20', 'width' => '15', 'height' => '5', 'price' => '25', 'description' => 'Cotton T-shirts']],
    ],

    // Named groups of scenario globs. `core` is the default
    'groups' => [
        'core' => ['domestic-*-small', 'domestic-*-two-parcels', 'domestic-*-heavy', 'intl-*-small'],
        'domestic' => ['domestic-*'],
        'international' => ['intl-*'],
        'quick' => ['domestic-*-small'],
        'full' => ['*-letter', '*-small', '*-medium', '*-heavy', '*-two-parcels', '*-oversize'],
        'freight' => ['*-pallet'],
    ],
];
