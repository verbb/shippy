# Live Tests

Live tests run Shippy's carriers against the carriers' sandbox APIs. They're how carrier work is developed and checked. The unit tests in `tests/Unit` replay recorded carrier responses and run on every change without credentials. Live tests show what carriers actually return today, and their recordings become those fixtures.

Live tests aren't part of `composer test`, because they need credentials, depend on carrier sandboxes being up, and return prices that change.

## Setup

Credentials stay in a private folder outside this repository. The runner refuses a folder inside it.

1. Create a folder, for example `~/shippy-live`, and copy `tests/Live/config.example.php` into it as `config.php`.
2. Add a `.env` file beside it with your credentials, one `NAME=value` per line, using the names `config.php` reads. Restrict it to your user with `chmod 600 .env`.
3. Point the runner at the folder with `export SHIPPY_LIVE_DIR=~/shippy-live`, or pass `--dir` each time.

Run `composer live -- --list` to see each profile and which settings it's missing.

## Running

```
composer live                                        # rates and tracking for every ready profile, `core` scenarios
composer live -- --carrier=AustraliaPost             # one carrier, or a profile such as AustraliaPost/st-test
composer live -- --scenario=domestic-*-heavy,intl-gb-london-small
composer live -- --scenario=full                     # every destination and package set
composer live -- --carrier=USPS --labels             # also create labels where they can't be billed
composer live -- --name=after-fix                    # add a name to the run folder
```

Each run writes to `runs/<date>-<name>/` in the private folder:

- `results/` holds what Shippy returned for each profile, operation and scenario: rates, tracking, labels, errors and failure categories.
- `recordings/` holds every request and response, with credentials, tokens and account numbers replaced by `[REDACTED]`, and label files replaced by their size.
- `meta.json` records the Shippy version, PHP version and options.

Scenarios come from `scenarios.php`: public landmark addresses in each carrier's country and abroad, and package sets from a letter to a two-parcel and an oversize shipment. Groups such as `core`, `quick`, `domestic`, `international` and `full` select common sets.

## Comparing Versions

Run the same profiles against a released version, then compare:

```
composer live -- --carrier=AustraliaPost --ref=1.4.1 --name=1.4.1
composer live -- --carrier=AustraliaPost --name=main
php tests/Live/compare.php <first run folder> <second run folder>
```

`--ref` reads that version's `src` from Git without changing your checkout, and works for 1.4.0 and later. The comparison lists rates added, removed or repriced, and changed tracking, labels, errors and failures.

## Labels

Live tests only run against carrier sandboxes. Profiles with `'mode' => 'production'` are listed as disabled and never run, because production labels are real, billable shipments, and production rates and tracking aren't needed to develop Shippy. Every request is also checked against the carrier's sandbox URLs in `sandboxes.php` before it's sent, and any other URL fails without leaving the machine. That covers older versions run with `--ref` that ignore `isProduction`, and carriers that use a production host for part of their API, such as USPS tracking. Carriers without a sandbox are covered by spec tests in `tests/Unit/Spec` instead.

Labels are only created with `--labels`, and only from the working copy. A sandbox that still bills labels can be marked `'safe' => false` in its profile, and never creates them. Runs with `--ref` or `--source` never create labels, because older versions may send sandbox labels to production. There's no option to override either.

## Turning Recordings Into Fixtures

Recordings are redacted, but read each one before copying it into `tests/fixtures`. Carriers can echo account details in unexpected fields. Then replay the response with `FakeTransport` in a unit test.
