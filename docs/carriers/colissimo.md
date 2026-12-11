# Colissimo
Shippy provides the following feature support for Colissimo.

- Rates

Colissimo don't offer live rates via their API, so Shippy calculates rates from La Poste's public [Colissimo prices from 1 January 2027](https://www.laposte.fr/tarif-colissimo), for home delivery. Rates are in euros and assume the parcel is sent from mainland France.

Parcels can weigh up to 30 kg, be up to 100 cm long and measure up to 150 cm in length + width + height. Parcels outside the European Union, Switzerland and the United Kingdom stop at 20 kg.

If you have your own prices from Colissimo, set a [price table](docs:get-started/price-tables) with the service codes below, and Shippy quotes from it in place of the built-in prices.

## Services
| Service code | What it quotes |
| --- | --- |
| `france` | France, Monaco and Andorra. |
| `emballage-france` | Prêt-à-Envoyer packs to France, Monaco and Andorra. |
| `outremer` | Outre-mer zones OM1 (Guadeloupe, Martinique, French Guiana, Réunion, Mayotte, Saint-Pierre-et-Miquelon, Saint-Martin and Saint-Barthélemy) and OM2 (New Caledonia, French Polynesia, Wallis and Futuna, and the French Southern Territories). |
| `economique-outremer` | Colissimo ECO Outre-mer, which La Poste only offers to zone OM1. |
| `europe` | The European Union, Switzerland, Liechtenstein, San Marino, the Vatican and the United Kingdom, which has its own price. |
| `international` | Zone B (Eastern Europe outside the European Union, Norway and the Maghreb) and zone C (everywhere else). |
| `emballage-international` | Prêt-à-Envoyer Monde packs to zones B and C. |
