# PostNL
Shippy provides the following feature support for PostNL.

- Rates

PostNL don't offer live rates via their API, so Shippy calculates rates from PostNL's published consumer prices with online franking. Rates are in euros and assume the parcel is sent from the Netherlands.

## Prices
Domestic letters, Brievenbuspakje+ and parcels, and international letters, use PostNL's prices from 1 January 2027, from [Tarieven en diensten 1 januari 2027](https://www.postnl.nl/api/assets/blt43aa441bfc1e29f2/bltbbf1c4a1222d298d/tarievenboekje-januari-2027.pdf).

PostNL prices international parcels and buspakjes per country, but has only published its 2027 parcel prices for Belgium, Germany, France, Spain, Italy, the United Kingdom and the United States. Parcels to those countries use the 2027 prices from the same booklet. Parcels to every other country, and buspakjes and small parcels abroad, use PostNL's prices per country from January 2026, from [Basisprijzen buspakjes en pakketten buitenland](https://www.postnl.nl/api/assets/blt43aa441bfc1e29f2/bltc1e6e2122987d099/landentarieven-consument-2026v2.pdf), until PostNL publishes its 2027 prices per country. A country PostNL doesn't list is quoted at PostNL's price for other European countries, or for the rest of the world.

If you have your own prices from PostNL, set a [price table](docs:get-started/price-tables) with the service codes below, and Shippy quotes from it in place of the built-in prices.

## Services
| Service code | What it quotes |
| --- | --- |
| `brief` | Letters, up to 2 kg and 38 x 26.5 x 3.2 cm. |
| `brievenbuspakje` | Brievenbuspakje+ in the Netherlands, up to 2 kg. Buspakje with track & trace abroad, up to 1 kg. |
| `pakket` | Parcels to the home address, up to 23 kg. Some countries stop at 20 kg. Domestic parcels up to 3 kg and 34 x 28 x 15 cm get the Klein pakket price. |
| `pakket-no-track-and-trace` | Klein pakket without track & trace abroad, up to 2 kg, 60 cm long and 90 cm in length + width + height. |
| `aangetekend` | Registered letters and parcels. |
| `verzekerservice` | Letters and parcels with Verzekerservice in the Netherlands, and insured parcels abroad. |
| `betaalservice` | Nothing. PostNL no longer offers Betaalservice (cash on delivery) at consumer prices. |
