# Changelog

## 1.6.0 - 2026-12-19

### Added
- Add price tables, which hold your own prices for a carrier, such as contract prices, and quote rates from them. Each row prices a service to a set of countries (or `domestic`) up to a maximum weight, with an optional price for each extra kilogram. Tables can be imported from and exported to CSV.
- Add pickup point lookups. `getPickupPoints()` returns the pickup points near an address for carriers that support them, `canFetchPickupPoints()` and `isPickupPointService()` say which carriers and services use them, and the `pickupPoint` label option sends the chosen point with the label.
- Add the `beforeFetchPickupPoints` and `afterFetchPickupPoints` events.
- Add `fetchPickupPoints()`, `getPickupPointOption()` and `getPriceTableRateResponse()` for carriers, including custom carriers.
- Add `getLogSecrets()` for carriers, which lists values that must never be logged or returned in an error.
- Add the Amazon Shipping carrier, with rates, tracking, PDF, PNG and ZPL labels, and Amazon Hub Counter lookups, for shippers in the United States, United Kingdom, France, Italy and Spain who don’t sell on Amazon.
- Add the bpost carrier, with PDF, PNG and ZPL labels through Shipping Manager, tracking, and post office, post point and parcel locker lookups. Rates come from your own price table, as bpost has no public prices for business customers.
- Add the Chilexpress carrier, with rates, tracking, image and EPL labels, and office and Pick Up shop lookups, for shipments within Chile.
- Add the Chronopost carrier, with rates from your contract through QuickCost, tracking, PDF and ZPL labels, and Chrono Relais pickup point lookups.
- Add labels, tracking and pickup point lookups to Colissimo. Labels and Point Retrait lookups need a Colissimo `apiKey`, or a `contractNumber` and `password`, and tracking uses La Poste’s Suivi API with an `okapiKey`. Rates are unchanged.
- Add the Colissimo `pickup-point` service code, for delivery to a Point Retrait, quoted from a price table.
- Add the `requireSignature`, `commercialName` and `trackingLanguage` settings to Colissimo.
- Add the DHL Parcel Benelux carrier, with PDF and ZPL labels, tracking and DHL ServicePoint lookups for parcels from the Netherlands, Belgium and Luxembourg. Rates come from your own price table, as DHL has no public prices for business customers.
- Add the DHL Parcel Germany carrier, with labels, tracking through Parcel DE Tracking, and Packstation and post office lookups. Rates come from your own price table, as DHL has no public prices for business customers.
- Add the DPD Benelux carrier, with labels, tracking and DPD Pickup parcel shop lookups through the DPD Shipper Webservice, for DPD Netherlands and DPD Belgium & Luxembourg. Rates come from your own price table, as DPD has no public prices.
- Add the DPD Germany carrier, with labels, tracking and parcel shop lookups through the DPD Cloud Service. Rates come from your own price table, as DPD Germany has no public prices.
- Add the Econt carrier, with rates, tracking, PDF labels, and office and Econtomat lookups through Econt’s e-Econt services, for shipments within Bulgaria.
- Add the GLS Canada carrier, with rates, tracking and PDF labels for parcels within Canada.
- Add the GLS Group carrier, with PDF, PNG and ZPL labels, tracking and ParcelShop lookups through GLS ShipIT. Rates come from your own price table, as GLS has no rates API.
- Add the InPost carrier, with labels, tracking and locker and pickup point lookups through the InPost Global API. Rates come from your own price table, as InPost has no rates API.
- Add the Mondial Relay carrier, with PDF and ZPL labels through Mondial Relay’s Connect API, tracking, and Point Relais® and locker lookups. Rates come from your own price table, as Mondial Relay has no rates API.
- Add the Nova Post carrier, with rates, tracking, PDF labels, and branch and locker lookups through Nova Post’s European API, for shipments from Poland and other European countries Nova Post serves.
- Add the Packeta carrier, with labels, tracking and pickup point and Z-BOX lookups for Packeta Pick-up Point and Packeta Home Delivery. Rates come from your own price table, as Packeta has no public prices for e-shops.
- Add labels, tracking and pickup point lookups to PostNL, through PostNL’s Shipment API v4, ShippingStatus API and Locations API v4, with the `apiKey`, `customerNumber` and `customerCode` settings. Without them, PostNL quotes rates as before.
- Add the PostNL `pakket-pickup-point` service code, for parcels delivered to a PostNL point. It has no built-in price, so quote it from a price table.
- Add the PostNord carrier, with tracking, PDF and ZPL labels, and service point lookups for MyPack Collect. Rates come from your own price table, as PostNord has no public prices.
- Add the Purolator carrier, with rates, tracking and PDF labels for shipments within Canada.
- Add the `clickAndDropShippingAccountName` and `parcelforceShippingAccountName` settings to Royal Mail, which name the Click & Drop shipping account each order is booked on, with Parcelforce services using the Parcelforce account. Neither is set by default, so orders are sent as before.
- Add `RoyalMail::getParcelforceServiceCodes()`, which lists the Parcelforce Worldwide services.
- Add StarTrack to Australia Post, with the `isStarTrack` and `starTrackPackagingType` settings and the StarTrack Road Express (`EXP`), Premium (`PRM`) and Fixed Price Premium (`FPP`) service codes.
- Add the `layoutTypes` label option to Australia Post, which sets the label layout for each print group.

### Changed
- Royal Mail, PostNL and Colissimo quote rates from a carrier’s price table in place of their built-in prices when one is set.
- Australia Post labels now send print settings for every label group, including International, Commercial, StarTrack, StarTrack Courier and On Demand.
- USPS rates now quote each package on its own and add the prices together, instead of multiplying the first package’s price. Prices change for shipments with packages of different sizes or weights, and a service is only offered when it can carry every package.
- Colissimo’s `supportsLabels()` and `supportsTrackingStatus()` now return `true`. Without credentials, `canCreateLabels()` and `canFetchTrackingStatus()` return `false`, and `getLabels()` and `getTrackingStatus()` return a configuration failure instead of throwing.
- PostNL tracking and labels now throw an `InvalidRequestException` when the API settings are missing, in place of a “Not implemented” exception.

### Fixed
- Fix the debug log recording carrier credentials. Passwords, API keys, secrets and tokens in request headers, payloads, URLs and responses are now logged as `[redacted]`.
- Fix carrier credentials sent in a URL, such as Fastway’s API key, appearing in the errors and failures returned when a request fails. They now read `[redacted]`.
- Fix UPS labels failing when a phone number has formatting. Numbers are now sent as digits, and left out when they have more than 15.
- Fix Royal Mail Click & Drop labels failing when a phone number has more than 25 characters. It’s now left out.
- Fix USPS labels failing when a first or last name has more than 50 characters. It’s now cut to fit.
- Fix Australia Post ZPL labels failing with the default layout.
- Fix Australia Post labels failing when the layout wasn’t valid for one of the print groups.

## 1.5.0 - 2026-12-10

### Added
- Add `Failure::getReference()`, which names the tracking number a failure relates to when several are fetched at once.
- Add `fetchLabelFile()`, `mergeResponseErrors()`, `combineTrackingResponses()` and `createUnavailableResponseData()` for carriers, including custom carriers.
- Add an optional `maxDimensionsSum` limit to static rate boxes, for carriers that limit a parcel’s length + width + height.
- Add the `productType` and `domesticProductType` settings to Aramex. `productType` is the express product rates are quoted for (`PPX`, the default), and `domesticProductType` quotes shipments within one country as that domestic product. It isn’t set by default, so domestic shipments are quoted as before.
- Add the Aramex `PPX`, `DPX` and `GPX` service codes.
- Add the `useShipmentPrices` setting to Australia Post, which quotes Shipping and Tracking rates with the total Australia Post charges for the shipment, including surcharges such as fuel. It’s off by default, and rates are named by their product ID when it’s on.
- Add the `includeVat` setting to Bring. It’s on by default, and quotes rates without VAT when it’s off.
- Add the `useNetPrices` setting to Bring, which quotes the net prices of your Bring customer agreement using your `customerNumber`. It’s off by default.
- Add the `transmitShipment` label option to Canada Post, which transmits each shipment as it’s created instead of adding it to a group. It’s off by default.
- Add `ColissimoRates::ZONE_UK`, for Colissimo’s United Kingdom prices.
- Add MyDHL API tracking to DHL Express. When `clientId` isn’t set, tracking uses the MyDHL `username` and `password`, instead of failing because the Shipment Tracking - Unified key is missing.
- Add the DHL Express Economy Breakbulk (`A`) service code.
- Add the `rateType` setting to FedEx, which quotes your account rate (`ACCOUNT`, the default) or FedEx’s list rate (`LIST`).
- Add the `trackingClientId` and `trackingClientSecret` settings to FedEx, for the keys of a separate FedEx Track API project. Tracking uses the `clientId` and `clientSecret` when they aren’t set.
- Add the `freightClass` and `subPackagingType` settings to FedEx Freight. Freight class 50 is still the default.
- Add the `clickAndDropServiceCodes` setting to Royal Mail, which maps Shippy service codes to your Click & Drop account’s service codes, so Click & Drop labels are booked on the service the rate was for. It’s empty by default, and labels for a service that isn’t mapped are sent without one, as before.
- Add the `includeReturnsLabel` setting to Royal Mail. It’s on by default, and Click & Drop labels stop asking for a returns label when it’s off.
- Add the `requireSignature` setting to UPS, which asks for a signature (`required`) or an adult signature (`adult`) on delivery. It’s off by default. Stores that already pass it, such as through Postie’s Require Signature setting, will see UPS’s signature charge in their rates.
- Add the USPS Media Mail and Library Mail single-piece, Priority Mail Cubic Soft Pack Tier 2, USPS Marketing Mail Parcels 3-Digit and USPS Marketing Mail Heavy Printed Matter service codes, which USPS returns but Shippy didn’t list.

### Changed
- Label file downloads now go through the labels request pipeline, so `beforeFetchLabels` and `afterFetchLabels` fire for them too.
- Binary responses, such as label files, are logged as their size rather than their content.
- Aramex Australia now uses aramexConnect’s current addresses (`api.aramexconnect.com.au` and `identity.aramexconnect.com.au`, with the `ac-api-au` scope), which replaced the Fastway addresses it used. Clients that are refused the new scope fall back to the Fastway `fw-fl2-api-au` scope.
- Aramex Australia and Aramex New Zealand now send package weights and dimensions as numbers, and the receiver’s email when the address has one.
- Aramex Australia and Aramex New Zealand tracking now has the latest scan’s description, and each scan has its own status and location.
- Aramex rates now have the product as their service code and name, such as `PPX` (Priority Parcel Express), instead of a blank one.
- Aramex now leaves out a blank `source`, and sends it as a number, as Aramex requires.
- Aramex tracking now returns a result for every tracking number, in the order they were given, and each event has its own status.
- The Aramex `DPX` service is now named Value Express Parcels, as Aramex names it, instead of Deferred Parcel Express.
- Australia Post Postage Assessment Calculator rates now quote each package on its own and add the prices together, instead of quoting every package as one combined parcel. Prices change for shipments with more than one package, and a service is only offered when it can carry every package.
- Australia Post Shipping and Tracking rates are now the total price for every package, instead of the first package’s price. Prices change for shipments with more than one package, and a product is only offered when it can carry every package.
- Australia Post labels now fire the `beforeFetchLabels` and `afterFetchLabels` events instead of the rate events, and their failures have the `labels` operation.
- Australia Post account numbers with fewer than 8 digits are now sent padded to 10 digits with leading zeros, as Australia Post requires. StarTrack account numbers are unchanged.
- Australia Post tracking and labels now need the API key, password and account number. Without them, `canFetchTrackingStatus()` and `canCreateLabels()` return `false` and tracking returns a configuration error instead of sending the Postage Assessment Calculator key to the Shipping and Tracking API.
- Australia Post Shipping and Tracking rates for destinations outside Australia now return a configuration error. They were priced as if the destination’s postcode were Australian.
- Australia Post label requests now include the third address line and company name, and trim names to Australia Post’s length limits.
- Bring rates now send package weights in grams, as Bring requires. They were sent in kilograms, so every rate was quoted for a package 1,000 times lighter and weight limits never applied. **Bring prices rise for most shipments, so check your shipping markups.**
- Bring rates now have the currency Bring quotes them in, such as NOK, and the number of working days for delivery.
- Bring rates now only quote the allowed service codes when they’re restricted, instead of every Bring service.
- Bring rates now send their price, delivery date and display options on the request instead of inside the consignment, and package IDs as text, as Bring’s API describes them.
- Bring services that Bring can’t quote no longer return a rate of zero, and every error for a service is kept.
- Bring labels now use the Booking API’s current endpoint, and mark bookings made with `isProduction` off with Bring’s `X-Bring-Test-Indicator` header, as Bring no longer reads the test indicator in the request.
- Bring labels now send whole-centimetre dimensions and the recipient’s phone number, and no longer send the Home Delivery half-pallet package type for every package.
- Bring labels now use the label in Bring’s booking response when it has one, instead of downloading it.
- Bring tracking now has the estimated delivery date, and a consignment number tracks every package in the consignment.
- Bring tracking now reports packages loaded for delivery as out for delivery, and packages delivered back to the sender as returned to sender.
- Bring tracking numbers Bring can’t find now return a tracking result with the not found status, alongside their error.
- Canada Post rates now quote each package on its own and add the prices together, instead of quoting every package as one parcel with their total weight. Prices change for shipments with more than one package, and a service is only offered when it can carry every package.
- Canada Post rates now send each package’s dimensions, so Canada Post applies its size limits and volumetric pricing. Prices can change for large, light parcels, and a service that can’t carry a parcel’s size is no longer offered for it, such as International Parcel Surface for some large parcels.
- Canada Post rates now send the contract ID when `contractId` is set, so contract customers are quoted the contract prices their labels are billed at. Prices change for these stores.
- Canada Post coverage (`COV`) is now bought for each package’s price, instead of always $100. Packages without a price still get $100 of coverage.
- Canada Post labels now create a shipment with its own label for each package, instead of one shipment with every package’s weight. If a package fails, labels for the remaining packages aren’t created.
- Canada Post labels are now picked up from the sender’s postal code, which Canada Post prices them from, instead of Canada Post’s Montreal sample postal code `H2B1A0`. The `requestedShippingPoint` label option still overrides it. Label prices can change.
- Canada Post labels now send their options as `true` and `false`, as Canada Post’s schema requires, instead of `1` and `0`.
- Canada Post labels to the United States and other countries now return a configuration failure without sending the shipment when the recipient has no phone number, which Canada Post requires on these labels. Labels within Canada are unchanged.
- Canada Post tracking numbers Canada Post can’t find now return a tracking result with the not found status, alongside their error.
- Canada Post’s `DOM.LIB` service is now named Library Materials, and `USA.TP.LVM` is named Tracked Packet - USA (LVM), as Canada Post names them.
- Update Colissimo rates to La Poste’s public prices from 1 January 2027, replacing the 2018 prices. Most prices rise and some fall, so check your shipping markups.
- Colissimo now prices the United Kingdom on its own, and Liechtenstein, San Marino and the Vatican with the European Union, as La Poste does.
- Colissimo now quotes Saint-Pierre-et-Miquelon, Saint-Martin and Saint-Barthélemy at Outre-mer zone OM1 prices, including Economique Outre-mer.
- Colissimo parcels are now limited to 100 cm long and 150 cm in length + width + height, and zone B and C parcels to 20 kg, as La Poste requires.
- Colissimo Prêt-à-Envoyer rates now use La Poste’s current packs.
- Colissimo Economique Outre-mer no longer returns rates for zone OM2 (New Caledonia, French Polynesia, Wallis and Futuna, and the French Southern Territories), because La Poste now only offers it to zone OM1.
- CouriersPlease rates now include CouriersPlease’s fuel surcharge and 10% GST, as CouriersPlease’s quote documentation requires. They were the freight charge alone. **CouriersPlease prices rise, so check your shipping markups.**
- CouriersPlease rates now send package weights to two decimal places, instead of rounding them to whole kilograms, and round dimensions up to whole centimetres. Prices can change.
- CouriersPlease requests now ask for JSON responses, as CouriersPlease requires.
- DHL Express rates and labels now send package weights and dimensions to three decimal places, instead of rounding them to whole kilograms and centimetres with a 1 kg minimum. Prices can change for parcels that aren’t a whole number of kilograms.
- DHL Express rates and labels no longer send the `3BX` packaging type, which DHL reserves for packaging agreed with DHL.
- DHL Express rates now use the price in your billing currency (`BILLC`), instead of whichever price DHL lists first.
- DHL Express requests now send the MyDHL API version they’re written for (`x-version: 3.4.1`).
- DHL Express addresses now always send the postal code, which DHL requires even when it’s blank, and the third address line. Addresses and contacts are trimmed to DHL’s length limits.
- DHL Express label contacts now use the company name as the person’s name when there isn’t one, and the other way around, and leave out a blank email or phone.
- DHL Express tracking now has the latest event’s description, and each event has its own status.
- DHL Express services `1`, `9`, `I`, `O` and `R` are now named Express Domestic 12:00, Parcel Product, Express Domestic 9:00, Express Domestic 10:30 and Globalmail, as DHL names them.
- DHL Express MyDHL tracking now asks DHL for each event’s time zone, and orders events by time instead of relying on the order DHL lists them in.
- FedEx rates now pick the account rate by its rate type, instead of whichever rate FedEx listed first. FedEx lists the account rate first, so prices only change if it didn’t.
- FedEx tracking numbers FedEx can’t find now return a tracking result with the not found status, alongside their error.
- FedEx addresses now leave out empty street lines and send the third line. States and provinces longer than two letters outside the US, Canada and Puerto Rico, such as `NSW`, are left out instead of being cut to two letters.
- FedEx label contacts now send the company name. FedEx Freight labels use the shipment sender’s name and phone number when the `shipper` address doesn’t have them.
- FedEx labels now ask FedEx to process every shipment straight away, instead of allowing it to process large shipments in the background, which Shippy never collected. A shipment FedEx still processes in the background is reported as an error.
- FedEx Freight rates and labels now return a configuration error when the freight account number, shipper or billing address is missing. `FedExFreight::getShipper()` and `getBilling()` can return `null`.
- FedEx Freight rates now send each package as one handling unit and one piece, instead of none. Prices didn’t change in FedEx’s sandbox, but they can change.
- FedEx and FedEx Freight requests now send weights, dimensions, prices and customs values as numbers, as FedEx’s API expects, instead of as text.
- FedEx labels no longer send `returnedDispositionDetail` unless it’s passed as a label option. Shippy sent `true`, which isn’t a value FedEx’s API takes.
- FedEx rates and labels for shipments that cross a border now describe each package’s goods with its description, or its content, instead of always sending “Products”, which FedEx rejects as too vague for a label. Packages with neither are still described as “Products”.
- Interparcel rates now use Interparcel’s service codes, such as `CPRO` for Couriers Please Road, as their service code.
- Interparcel package dimensions are now sent in whole centimetres, rounded up, as Interparcel requires. Prices can change for parcels with part-centimetre dimensions.
- Interparcel shipments that are booked but not yet collected now have the pre-transit tracking status instead of in transit.
- New Zealand Post domestic rates now send your `accountNumber`, so they’re your account’s prices instead of New Zealand Post’s list prices, as international rates already were. **Domestic prices change, so check your shipping markups.**
- New Zealand Post rates now quote each package on its own and add the prices together, instead of quoting every package as one parcel with their total weight and stacked height. Prices change for shipments with more than one package, and a service is only offered when it can carry every package.
- New Zealand Post rates now send weights in kilograms with decimals, instead of rounding them to whole kilograms (at least 1 kg). Prices can change for parcels that aren’t a whole number of kilograms.
- New Zealand Post international rates now send dimensions in millimetres, as New Zealand Post requires, instead of centimetres. Prices can rise for large, light parcels.
- New Zealand Post international rates now send each package’s price as its value, instead of always $100. Packages without a price are still valued at $100.
- New Zealand Post domestic rates now include mandatory add-ons, such as rural delivery, when New Zealand Post doesn’t return a price including surcharges.
- New Zealand Post rates now have the `NZD` currency.
- New Zealand Post labels now need the `siteCode` setting, which New Zealand Post requires, and return a configuration error without it. Labels were sent with a site code of 0 before.
- New Zealand Post labels now check the consignment once a second until New Zealand Post has created them, for up to 30 seconds, instead of checking once after five seconds. PDF labels are downloaded once for the consignment, instead of once for each package.
- New Zealand Post domestic labels now send weights and dimensions with decimals, instead of rounding them to whole kilograms and centimetres.
- New Zealand Post labels now have New Zealand Post’s label ID, and tracking has the latest event’s description, who signed for the parcel, and each event’s status.
- New Zealand Post tracking now takes its status from the latest event, and reports label created as pre-transit, delivery attempts and expired ParcelPods as failed delivery, parcels ready to collect as available for pickup, returns as returned to sender, international deliveries as delivered, and cancelled imports as cancelled.
- New Zealand Post tracking numbers New Zealand Post can’t find now return a tracking result with the not found status, alongside their error.
- Update PostNL rates to PostNL’s consumer prices from 1 January 2027, replacing the 2018 prices. International parcels are now priced per country. Parcels to Belgium, Germany, France, Spain, Italy, the United Kingdom and the United States use PostNL’s 2027 prices. Parcels to other countries, and buspakjes and small parcels abroad, use PostNL’s January 2026 prices until it publishes its 2027 prices per country. Most prices rise and some fall, so check your shipping markups.
- PostNL domestic parcels are now limited to 23 kg, and international parcels to 23 kg or 20 kg depending on the country, as PostNL requires.
- PostNL Pakket rates now use the cheaper Klein pakket price for domestic parcels up to 3 kg and 34 x 28 x 15 cm.
- PostNL Betaalservice no longer returns rates, because PostNL no longer offers cash on delivery at consumer prices. The service code still works.
- PostNL and Colissimo rates now have the `EUR` currency.
- Royal Mail now quotes Jersey, Guernsey and the Isle of Man its UK services at UK prices, as Royal Mail doesn’t include them in its international zones. They were quoted International Standard, Tracked and Economy at World Zone 1 prices. Parcelforce prices for them don’t change. **Prices change for these destinations, so check your shipping markups.**
- Royal Mail Click & Drop labels now send the API key with the `Bearer` prefix Click & Drop requires. Keys entered with the prefix are sent as they are.
- Royal Mail Click & Drop labels now book each package as a letter, large letter, small parcel or medium parcel from its size and weight, instead of always as a parcel. Parcels sent abroad and Parcelforce packages are still booked as parcels. Click & Drop’s price can change for small items.
- Royal Mail Click & Drop labels no longer send the store’s address as the order’s billing details, which Click & Drop only needs for address book recipients. Pass `billing` as a label option if your account needs it.
- Royal Mail Click & Drop labels now send UK, Channel Islands and Isle of Man postcodes with their space, such as `NR21 0AA`.
- TNT Australia now honours `isProduction`. When it’s off, rates use TNT’s UAT environment (`uat.tntexpress.com.au`), which returns test prices. **If you use production credentials with `isProduction` off, turn it on when you update, or you’ll get test prices.**
- TNT Australia now rounds package dimensions up to whole centimetres, as TNT requires, and sends weights to the gram instead of rounding them to the nearest kilogram. Prices can change.
- TNT Australia’s shipping date is now the next working day in the collection address’s time zone, and moves to the following working day when TNT reports it’s a public holiday in the collection state.
- TNT Australia rates for destinations outside Australia now return a configuration error without a request, as TNT only quotes domestic shipments.
- TNT Australia rates now have the estimated delivery date.
- UPS `includeInsurance` now sends each package’s price as its declared value, the same as `addDeclaredValue`. It had no effect before, so rates change for stores that turned it on.
- UPS labels for shipments that cross a border now send the packages’ description, or their content, as the description of goods UPS requires.
- UPS tracking now reports a label that UPS hasn’t received yet as pre-transit instead of in transit, and adds out for delivery and cancelled (voided) statuses.
- UPS tracking numbers UPS can’t find now return a tracking result with the not found status, alongside their error.
- UPS addresses now send the company name as the contact name, with the person’s name as the attention name, trimmed to UPS’s 35-character limit.
- UPS access token requests now send the account number as the merchant ID, instead of the Client ID.
- UPS rate requests now send the number of packages as text and the payment details as a list, as UPS’s Rating API documents, and no longer send phone numbers or emails, which it doesn’t take.
- UPS label requests now send package dimensions rounded to whole numbers, as UPS’s Shipping API expects and the same way UPS rounds them for billing, and no longer send a piece count for the shipment.
- UPS requests now flag only a residential recipient’s address as residential, sending `Y` as UPS’s examples do, instead of sending `true` on every residential address, including the shipper’s.
- USPS now honours `isProduction`. When it’s off, rates, payment authorisation and labels use USPS’s Testing Environment for Mailers (`apis-tem.usps.com`) instead of production. Shippy used to send every request to production, so labels created with `isProduction` off were real and charged to your USPS account. **If you use production credentials with `isProduction` off, turn it on when you update, or you’ll get test rates and labels.** Tracking always uses production, as USPS has no test environment for it.
- USPS rates now return one rate for each service code, preferring the standard rate over one that needs a drop-off at a destination facility, such as DDU or DSCF. Some services were listed more than once at different prices, and the cheapest could be a destination entry price that the label wouldn’t match. Prices change for these services.
- USPS rates now quote USPS’s total price, including fees such as the nonstandard length and volume fees, and pound postage for Heavy Printed Matter. Shippy used to quote the postage alone, so these prices rise, by $21 to $35 for parcels over 2 cubic feet. Check any markups you apply to USPS rates.
- USPS rate and label requests now send a package’s longest side as its length and the next longest as its width, as USPS requires. Prices can change for packages measured in another order.
- USPS labels now use the processing category and destination entry facility of the rate from `getRates()`, instead of always machinable with no destination entry, and send the company name as the firm.
- USPS international labels now return a configuration failure without sending the label request when the request has no customs form, which USPS requires and Shippy doesn’t build yet. A customs form added to the request in the `beforeFetchLabels` event is still sent.

### Fixed
- Fix tracking errors being lost for every tracking number except the last, for Aramex Australia, Aramex New Zealand, Bring, Canada Post, DHL Express, Interparcel, New Zealand Post, Royal Mail, UPS and USPS.
- Fix failed label downloads throwing an exception or being lost for Australia Post, Bring, Canada Post and New Zealand Post. They’re now reported as label errors.
- Fix empty label downloads being returned as labels.
- Fix Aramex Australia and Aramex New Zealand parcels that have been picked up being reported as available for pickup. The pick up scan now means in transit.
- Fix Aramex Australia and Aramex New Zealand errors, such as an unknown suburb, only reporting a shortened HTTP error. They now report aramexConnect’s error code and message, and any suburbs it suggests.
- Fix Aramex Australia and Aramex New Zealand labels failing when aramexConnect returns the new consignment as `consignmentId`, as its documentation describes. The label number is now looked up from the consignment.
- Fix Aramex tracking for more than one tracking number, or for a number with one tracking update, returning no numbers or statuses. Several numbers are now sent as one list, as Aramex requires.
- Fix Aramex tracking errors, such as invalid credentials, and numbers Aramex can’t find not being reported. Numbers Aramex can’t find now have the not found status.
- Fix Australia Post labels always failing, because package dimensions were sent with two decimal places.
- Fix Australia Post multi-package rates from the Postage Assessment Calculator returning a blank rate when Australia Post rejected the combined parcel.
- Fix Australia Post tracking for consignment numbers, which Shippy saves as a label’s tracking number, returning an unknown status and no events.
- Fix Australia Post tracking failing for more than 10 tracking numbers.
- Fix Australia Post error messages not being reported, including errors for individual items in Shipping and Tracking rates.
- Fix Australia Post label print preferences not matching the Shipping and Tracking API.
- Fix international Australia Post rates using Australia Post’s service names instead of Shippy’s.
- Fix Australia Post Shipping and Tracking rates rounding weights to one decimal place, which could quote a parcel just over a price band, such as 0.54 kg, at the cheaper band below it. Weights now have three decimal places, as Australia Post describes them.
- Fix Australia Post tracking for StarTrack consignments returning an unknown status and missing the consignment’s own events.
- Fix Australia Post tracking errors for unknown tracking numbers having no description, and rate limit errors losing their code.
- Fix Bring labels always failing, because the client URL header was misspelt.
- Fix Bring rate requests that Bring rejects, such as for missing package details, only reporting a shortened HTTP error instead of Bring’s message.
- Fix Bring’s Mailbox Parcel service names being swapped. `3570` is the mailbox parcel with an RFID tag and full tracking, and `3584` the one without.
- Fix most Canada Post tracking statuses being unknown. Tracking now reports pre-transit, in transit, out for delivery, available for pickup, failed delivery, returned and delivered statuses, from the newest event that has one, and each event has its own status.
- Fix Canada Post tracking event times ignoring their time zone, and events without a date being dated now.
- Fix Canada Post deliveries to parcel lockers, concierges, mailrooms and delivery partners keeping the previous tracking status. They’re now delivered, as Canada Post lists them.
- Fix Canada Post labels printing “Sender” as the sender’s company, and leaving out the sender’s phone, the second address line, and the destination’s company and phone. Names and addresses are now trimmed to Canada Post’s length limits.
- Fix Canada Post labels failing for dimensions with more than one decimal place, such as parcels measured in inches.
- Fix Canada Post error messages not being reported with their code and description.
- Fix Colissimo pricing Germany as a rest-of-world destination.
- Fix Colissimo pricing French Guiana as a rest-of-world destination and Guyana as Outre-mer.
- Fix Colissimo pricing Morocco as zone C and Macau as zone B.
- Fix Colissimo zone B and C parcels between 10 and 20 kg having no rates.
- Fix Colissimo Economique Outre-mer parcels between 20 and 30 kg getting the 20 kg price.
- Fix CouriersPlease rates always failing with a type error instead of returning rates or CouriersPlease’s error message.
- Fix DHL Express failing when `shipDateTime` is blank, a date string or a `DateTimeImmutable`. A blank or invalid value now uses the current time, as an unset ship date does.
- Fix DHL Express MyDHL tracking reporting customs clearance, clearance delays, missed deliveries and several other DHL events as unknown.
- Fix DHL Express labels for shipments with more than one piece only returning the first label. Each label page DHL returns is now its own label.
- Fix FedEx labels for shipments with more than one package always failing. Each package now has its own label and tracking number.
- Fix FedEx Freight labels always failing. They’re now created with FedEx’s Freight LTL API.
- Fix most FedEx tracking statuses being unknown, and delivery updates, location changes and parcels ready for pickup being reported as errors. Each tracking event now has its own status.
- Fix FedEx tracking failing for more than 30 tracking numbers.
- Fix FedEx Freight comparing its 150 lb minimum with package weights in kilograms for shipments from outside the US.
- Fix Interparcel rates and tracking always failing since Interparcel retired its `api.au.interparcel.com` API. Shippy now uses Interparcel’s current API at `api.interparcel.com`, with version 3 quotes and version 1 tracking.
- Fix Interparcel’s “All” option (`*`) and blank values being sent as courier, service level and pickup type filters. They now return every option, and service levels are sent in lower case, so `sameDay` matches Interparcel’s `sameday`.
- Fix Interparcel errors, such as an invalid address or an API key that isn’t authorised for the server’s IP address, being lost. Rates now return them as errors, and tracking numbers Interparcel can’t find return the not found status with Interparcel’s message.
- Fix Interparcel’s out for delivery tracking status being unknown, and tracking events having no status.
- Fix Interparcel tracking links going to a page that no longer loads. They now go to `au.interparcel.com/tracking/`.
- Fix New Zealand Post domestic rates being zero, and so left out, when New Zealand Post returns only the GST-inclusive price its API documents.
- Fix New Zealand Post labels returning nothing when New Zealand Post couldn’t create them, or hadn’t finished within five seconds. Each label’s error is now reported with its tracking number.
- Fix New Zealand Post error messages, such as an invalid address or an unknown tracking number, not being reported.
- Fix New Zealand Post requests being sent with an empty access token when New Zealand Post doesn’t return one, instead of reporting why.
- Fix PostNL returning no rates for Norway, Switzerland, Greece, Cyprus, Malta and the other countries in PostNL’s former EUR3 zone.
- Fix PostNL rate classes failing to load on case-sensitive file systems when used before `PostNLRates`.
- Fix Royal Mail label options being ignored. They’re now added to the Click & Drop order, so you can send fields such as `orderReference` and `postageDetails`.
- Fix Royal Mail Click & Drop labels for orders with several packages losing every package’s tracking number except the order’s. The label response’s `trackingNumbers` has every package’s number, and the label uses the first package’s number when the order has none.
- Fix Royal Mail tracking errors, such as an unrecognised tracking number, only reporting a shortened HTTP error instead of Royal Mail’s error code and description. Click & Drop requests it can’t process now report its message too.
- Fix Royal Mail price tables without the current year’s prices using prices from a band that hasn’t started yet. No current price changes.
- Fix TNT Australia rates always failing, as TNT moved its Rated Transit Time service to `api.tntexpress.com.au` and the old address returns 404.
- Fix TNT Australia errors, such as a wrong login or an invalid suburb and postcode, returning no rates without an error.
- Fix TNT Australia returning no rates when TNT offers only one service.
- Fix UPS labels returning no tracking number or label image since the move to the v2409 Shipping API. Shipments with several packages now return a label for each package, and a shipment UPS created without a label is reported as an error.
- Fix blank UPS service names for shipments from the European Union, and for services such as UPS Express 12:00 and UPS Worldwide Express Freight.
- Fix UPS rates sending a blank pickup type when none was set, instead of the Daily Pickup default.
- Fix UPS label requests missing the request option the Shipping API requires.
- Fix USPS labels rounding weight and dimensions to whole pounds and inches, which could label a 0.4 lb parcel at 1 lb.
- Fix most USPS tracking statuses being unknown and out for delivery parcels showing as in transit. Tracking now includes USPS’s expected delivery date.
- Fix USPS tracking returning nothing when USPS returns a single result instead of a list.
- Fix the USPS `PRIORITY_MAIL__SP` service being named “PMOD DSCF Single-piece” instead of “Priority Mail Single-piece”.
- Fix failed USPS Tracking 3.0 lookups having no tracking number and an unknown status, instead of a not found or error status.
- Fix the USPS Tracking 3.2 error being lost when Tracking 3.0 also failed, and earlier results being looked up again on Tracking 3.0.
- Fix USPS international labels being sent with a domestic address and domestic image options, so the destination country was missing. International labels also need a customs form, which Shippy doesn’t send yet.
- Fix USPS international labels being reported as having no tracking number, because USPS returns it as `internationalTrackingNumber`.
- Fix USPS labels using USPS’s price SKU as their label ID, so labels for the same service shared an ID and a label without a SKU threw an error. The label ID is now the tracking number.

### Deprecated
- Deprecate the Sendle carrier. Sendle closed its API in January 2026, so every request now returns a configuration failure.
- Deprecate the UPS Freight carrier. UPS stopped supporting its freight APIs on 1 May 2024, so every request now returns a configuration failure.
- Deprecate the Fastway carrier, which is now Aramex Australia. Use the Aramex Australia carrier instead. Fastway rates, which have never worked, now return a configuration failure.

### Removed
- Remove the USPS `SA__` and `USPS_MARKETING_MAIL__` service codes. They aren’t USPS mail classes, so they never returned a rate. USPS Marketing Mail rates use the `MARKETING_MAIL_PARCELS__` codes.
- Remove the Canada Post Delivered Tonight (`DOM.DT`), Priority Worldwide (`USA.PW.ENV`, `USA.PW.PAK`, `USA.PW_PARCEL`, `INT.PW.ENV`, `INT.PW.PAK` and `INT.PW.PARCEL`) and `USA.SP.AIR.LVM` service codes, which Canada Post no longer offers.
- Remove the Bring `0334`, `0335`, `0339`, `0345`, `0348`, `1000`, `1002`, `1020`, `1202`, `1206`, `1312`, `1736`, `1885`, `1988`, `3110`, `MAIL` and `VIP25` service codes, which Bring no longer offers. They returned an error on every rate request.

## 1.4.1 - 2026-12-10

### Fixed
- Fix Royal Mail, PostNL and Colissimo returning no rates when BoxPacker 4 is installed.
- Fix blank package dimensions, weights and prices throwing an error. They’re now treated as missing, like empty values.
- Fix package values that aren’t numbers throwing a type error. They’re now reported as a configuration error naming the value.
- Fix Canada Post rates and tracking failing when the response has a single rate or tracking event.
- Fix Canada Post rejecting lowercase postal codes.
- Fix Canada Post label errors being lost when a label couldn’t be created.
- Fix Bring label booking errors not being reported.
- Fix Bring tracking events always being empty.
- Fix Bring rates having no service name.
- Fix Bring tracking URLs, which now open Bring’s public tracking page.
- Fix Royal Mail tracking failing when a parcel has no status category.
- Fix Royal Mail Click & Drop labels sending a request with an empty API key. It’s now reported as a configuration error.
- Fix Royal Mail reporting tracking as available without API credentials.
- Fix Royal Mail rates failing without a rates type, and returning no rates or error for an unknown rates type.
- Fix USPS label errors being replaced by a type error, and payment authorization errors being lost.
- Fix UPS tracking failing for packages with no activity.
- Fix DHL Express label errors being replaced by a type error.
- Fix DHL Express rates having no currency.
- Fix FedEx rates having no service name for international services from the US and for shipments from Great Britain.
- Fix FedEx tracking not reporting errors for unknown tracking numbers.
- Fix Australia Post label errors being lost when shipments couldn’t be created.
- Fix Australia Post labels failing when a label isn’t ready to download.
- Fix New Zealand Post labels failing because label downloads weren’t authorised.
- Fix Aramex Australia and Aramex New Zealand returning error responses as PDF labels when a label download failed.

## 1.4.0 - 2026-12-09

### Added
- Add structured failures to rate, tracking and label responses. `getFailures()` returns a `Failure` model for each error, with its category (configuration, transport, HTTP, authentication, parse or carrier), carrier, operation, HTTP status code and original exception ([#12](https://github.com/verbb/shippy/issues/12)).
- Add the `httpHandler` carrier setting, to send every request a carrier makes through your own Guzzle handler, such as for middleware or testing. Custom carriers should create their clients with `createHttpClient()` so the handler is used.
- Add `canFetchRates()`, `canFetchTrackingStatus()`, `canCreateLabels()` and `getAvailableLabelFormats()` to carriers, which take each carrier's settings into account. Royal Mail only reports labels when Click & Drop labels are turned on and an API key is set.
- Add the `handle` carrier setting, to keep rates and errors from several accounts with the same carrier apart.

### Changed
- Shippy now requires Guzzle 7.2 or later, which its HTTP error handling already relied on.
- Connection errors are no longer reported with a `500` status code in error messages, as no response was received.

### Fixed
- Fix carrier responses that couldn't be parsed as JSON or XML being treated as empty successful responses. They're now reported as errors.
- Fix successful carrier responses always reporting a `200` status code.
- Fix allowed service codes matching different codes that PHP compares as equal, such as `01` and `1`.

## 1.3.0 - 2026-12-09

### Added
- Add Royal Mail static rates for the October 2026 price changes.
- Add April 2026 Royal Mail Post Office rates for Parcelforce globalpriority Europe (Euro Priority) and globalpriority ROW (Global Priority), up to 10kg.
- Add Royal Mail online rates for Parcelforce express10, expressAM, express24, express48, express48large, globalpriority Europe, globalpriority ROW, globalexpress and irelandexpress, from Parcelforce's October 2026 online prices. irelandexpress is only offered from Northern Ireland postcodes.
- Add Royal Mail Tracked 24 with Signature and Tracked 48 with Signature services.
- Add Royal Mail Post Office International Tracked Heavier rates for medium parcels up to 20kg.

### Changed
- Royal Mail online International Tracked rates now include medium parcels up to 20kg, and International Tracked & Signed now only covers letters and large letters, matching Royal Mail's current services.
- Royal Mail International Tracked and International Tracked & Signed rates are now offered to every destination, as Royal Mail now serves over 240 destinations. International Tracked Heavier is limited to 10kg for the Cayman Islands, Cuba and Gambia.
- Royal Mail International Tracked rates now add £3.10 for cover up to £250 for each package worth more than the included £50, and aren't offered for packages worth more than £250, when compensation checks are on.
- Royal Mail Parcelforce extra cover now uses the April 2026 bands of £7 up to £750, £30 up to £1,000 and £65 up to £2,500.
- Royal Mail no longer returns International Signed rates, or Post Office rates for Parcelforce globalexpress, irelandexpress, globaleconomy and globalvalue, from April 2026. These services are no longer sold.
- Royal Mail no longer returns Post Office rates for Parcelforce express9 from April 2026.
- Royal Mail Parcelforce UK express rates now add extra cover for each package worth more than the included £150, and aren't offered for packages worth more than £2,500.
- Royal Mail International Tracked & Signed rates aren't offered for packages worth more than the included £20, when compensation checks are on.
- Rename the Royal Mail "Parcelforce Worldwide Euro Priority" service to "Parcelforce Worldwide Global Priority Europe", and "Parcelforce Worldwide Global Priority" to "Parcelforce Worldwide Global Priority Rest of World", matching Parcelforce's service names. Service handles are unchanged.

### Fixed
- Fix Royal Mail Signed For rates adding the Signed For fee twice since the October 2025 rates.
- Fix Royal Mail online International Tracked and International Tracked & Signed rates using the wrong zone's prices, and use Royal Mail's country-specific prices where they apply.
- Fix incorrect April 2026 Royal Mail Post Office rates for 2nd Class, 2nd Class Signed For, Special Delivery, International Standard, International Economy and International Tracked & Signed.
- Fix Royal Mail always using the newest rate table, even before its prices took effect.
- Fix Royal Mail Tracked 24 and Tracked 48 rates being offered for packages worth more than their £75 included compensation, when compensation checks are on.
- Fix Royal Mail Signed For rates being offered for packages worth more than their £20 included compensation, when compensation checks are on.
- Fix Royal Mail Tracked 24 and Tracked 48 rates including VAT when VAT is turned off.
- Fix Royal Mail Parcelforce international rates removing VAT when VAT is turned off. These prices are zero-rated.
- Fix Royal Mail Parcelforce express10 and expressAM Post Office rates not being returned since the October 2025 prices.
- Fix Royal Mail Parcelforce zones for the Philippines, Fiji and American Samoa.
- Fix Royal Mail Special Delivery rates always using the price for £750 cover, and being offered for packages worth more than £2,500, when compensation checks are on.
- Fix Royal Mail, Colissimo and PostNL rates being returned for shipments with several packages when one of them doesn't fit the service.
- Fix rates not being returned for packages without a price.
- Fix Royal Mail Parcelforce international rates for shipments with several packages charging each package for the weight and value of the whole shipment.
- Fix Royal Mail tracking sending the wrong API credential headers.
- Fix Royal Mail Click & Drop labels not reporting orders or labels that Click & Drop couldn't create, and failing when an order was created without a label.

## 1.2.26 - 2026-11-24

### Changed
- USPS tracking now uses the Tracking 3.2 API, which looks up to 35 tracking numbers per request. Apps without Tracking 3.2 access, and the legacy API, continue to use Tracking 3.0 until USPS retires it on July 31, 2027 ([#24](https://github.com/verbb/shippy/issues/24)).

## 1.2.25 - 2026-09-26

### Added
- Add carrier-independent label format selection, shipment defaults, carrier capability discovery, and more output formats across supported carriers ([#22](https://github.com/verbb/shippy/issues/22)).
- Add support for selecting cropped or full-page Sendle labels.

### Fixed
- Return the correct label MIME type for non-default carrier formats and preserve multiline USPS label data.

## 1.2.24 - 2026-09-26

### Fixed
- Fix DHL Express label responses reporting non-PDF label formats as PDFs, and document how to request them ([#22](https://github.com/verbb/shippy/issues/22)).

## 1.2.23 - 2026-08-12

### Fixed
- Fix Royal Mail `checkCompensation` comparing postage prices to compensation limits instead of the shipment value, which caused most rates (including Tracked 24/48) to never return.

## 1.2.22 - 2026-06-25

### Added
- Add default HTTP connect and request timeouts to `HttpClient`.
- Implement access token caching in the FedEx, USPS, New Zealand Post, Aramex Australia, and Aramex New Zealand carriers.

### Changed
- Resolve the HTTP client inside `AbstractCarrier::request()` so OAuth and transport failures are caught consistently.
- Isolate carrier failures in `Shipment::getRates()` and `Shipment::getLabels()` so one carrier outage does not abort the entire request.
- Catch and record errors in `AbstractCarrier` rate, tracking, and label fetch helpers.
- Refactor OAuth token handling in FedEx, USPS, New Zealand Post, Aramex Australia, and Aramex New Zealand carriers to extract access tokens before building authorization headers.

### Fixed
- Fix carrier outages (e.g. FedEx DNS/connection failures) throwing uncaught exceptions instead of returning error responses ([#21](https://github.com/verbb/shippy/issues/21)).

## 1.2.21 - 2026-06-16

### Added
- Add Royal Mail static rates for October 2025 and April 2026 price changes.

## 1.2.20 - 2026-06-15

### Changed
- Set HTTP client for the request in AbstractCarrier.
- Implement access token caching in UPS carrier.

### Fixed
- Fix PHP warning when UPS access token cache is empty.

## 1.2.19 - 2026-05-26

### Fixed
- Fix an error with return type for `jsonSerialize()`.

## 1.2.18 - 2026-05-06

### Added
- Add support for `illuminate/collections` 13.0+.

## 1.2.17 - 2026-04-24

### Added
- Add support for USPS setting a `priceType` to control Contract/Commercial/Retail rates.

## 1.2.16 - 2026-01-26

### Added
- Add extra debug information to requests for HTTP method and base URI.

### Fixed
- Fix UPS OAuth calls not using the `v1` version endpoint.

## 1.2.15 - 2025-11-19

### Fixed
- Fix an error for UPS Tracking requests.

## 1.2.14 - 2025-11-07

### Changed
- Update UPS API version to `v2409`.

## 1.2.13 - 2025-10-04

### Added
- Add support for decimal dimension/weight units for domestic Australia Post PAC rates.

### Changed
- Improve UPS response warnings, and better handling for tracking responses.

## 1.2.12 - 2025-08-29

### Fixed
- Fix UPS rate handling when no service code can be found.

## 1.2.11 - 2025-08-12

### Changed
- Use shipper address in request for FedEx Freight.

### Fixed
- Fix support for `dvdoug/boxpacker:^4.0`.
- Fix handling for StarTrack account numbers for the Australia Post carrier, by removing zero-padding to account numbers.

## 1.2.10 - 2025-07-11

### Added
- Add support for `dvdoug/boxpacker:^4.0`.

### Fixed
- Fix a rounding error for Australia Post (Shipping & Tracking API).

## 1.2.9 - 2025-07-01

### Fixed
- Fix autoloading issue with Royal Mail post office rates.

## 1.2.8 - 2025-06-27

### Added
- Add correct currency to Royal Mail rates.
- Add support for boxes and rates to store currency.
- Add April 2025 pricing for Royal Mail.

## 1.2.7 - 2025-04-06

### Fixed
- Fix FedEx carrier not showing correct rates for negotiated rates.

## 1.2.6 - 2025-03-27

### Changed
- Update packages to return a miminum value for weight and dimensions based on the decimal rounding given.

## 1.2.5 - 2025-03-11

### Added
- Add support for multi-box rates for USPS.

## 1.2.4 - 2025-03-07

### Added
- Support Laravel Collections 12. (thanks @tm1000).

## 1.2.3 - 2025-03-06

### Changed
- Update FedEx tracking URL.

## 1.2.2 - 2025-03-05

### Added
- Add `carrier` to Label, Rate and Tracking events.

## 1.2.1 - 2025-03-03

### Changed
- Update UPS to use `transId` and `transactionSrc`.

## 1.2.0 - 2025-02-12

### Changed
- USPS service codes are now provided in the format `{mailClass}__{rateIndicator}__{processingCategory}`.
- USPS service codes are now expanded to allow more fine-grained control.

## 1.1.2 - 2025-02-11

### Added
- Add support for legacy USPS API.

## 1.1.1 - 2025-01-30

### Changed
- Update `symfony/event-dispatcher` and `symfony/serializer` packages to support `^5.0`.

### Fixed
- Add missing FedEx service codes.

## 1.1.0 - 2024-12-06

### Added
- Add Online and Post Office rates for Royal Mail.

### Changed
- Extract all static rate providers into separate files.
- Update Royal Mail International tracked options for some countries.
- Royal Mail rates now default to Online rates.

## 1.0.11 - 2024-12-05

### Added
- Add 2024 pricing for Royal Mail.
- Add constants for Royal Mail.

### Fixed
- Fix an error with box-packing for static rates.
- Fix static rates box-sizing not working correctly.

## 1.0.10 - 2024-10-03

### Fixed
- Fix total-value package functions enforcing integer values.

## 1.0.9 - 2024-10-03

### Changed
- Update `getTotalWidth` and `getTotalLength` function to assume multiple boxes will be stacked for better rate handling.

## 1.0.8 - 2024-10-01

### Changed
- Change USPS behaviour to now only return the cheapest rate for the same service code to prevent unnecessary duplicate rates.

### Fixed
- Fix USPS rates not using a minimum dimension/weight value for packages.

## 1.0.7 - 2024-08-25

### Added
- Add support for tax-inclusive rates for UPS, where applicable.

### Changed
- Improve USPS rates by not returning duplicate services (that have the same price, just different description).
- Update USPS service codes for new API.

## 1.0.6 - 2024-08-03

### Fixed
- Fix rounding of parcel dimension and weights for Australia Post for more accurate rates.

## 1.0.5 - 2024-07-26

### Added
- Add `includeInsurance` for UPS packages.
- Add `DeclaredValue` for UPS packages.

### Fixed
- Fix UPS `pickupType` reference.

## 1.0.4 - 2024-07-25

### Fixed
- Fix New Zealand Post package rounding for rates.
- Fix packages not retaining destination weight/dimension units when being converted.

## 1.0.3 - 2024-07-24

### Changed
- Update deprecated `${var}` in strings to `{$var}`.

### Fixed
- Fix Guzzle truncating error messages in responses.
- Fix an error when catching Guzzle-based errors.

## 1.0.2 - 2024-07-19

### Added
- Add Aramex New Zealand carrier.

### Fixed
- Fix Aramex Australia rates response.

## 1.0.1 - 2024-07-11

### Fixed
- Fix UPS addresses using `Residential` and not `ResidentialAddressIndicator`.
- Fix setting “residential” to be false for all addresses.

## 1.0.0 - 2024-05-26

- Initial release
