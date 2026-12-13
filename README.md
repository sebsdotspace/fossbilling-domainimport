# FOSSBilling TLD Import

An admin extension for reviewing registrar catalogues, adding TLDs and updating registrant field definitions. No customer domains, orders, billing or scheduled imports are involved. Domain Pricing Sync remains responsible for existing selling prices.

## Requirements

- PHP 8.3+ and the adapter-aware build of Domain Pricing Sync. Older copies also report 0.1.0, so the importer checks for the shared `getTldPricing()` method and field diagnostics support at runtime.
- A configured registrar adapter with `public function getTldPricing(array $tlds = [], bool $includeFields = false): array`. Both extensions use Pricing Sync’s account discovery and quote validation. Install the updated adapter and Pricing Sync before enabling this build.
- To support TLD Import, the registrar plugin must supply any required registrant fields during import and handle the collected values during registration. See [registrar plugin requirements](UPSTREAM-TLD-PRICING.md#registrant-fields-for-tld-import).
- Development core with configurable TLD fields, display notices, syntax hints and validation patterns from [PR #4790](https://github.com/FOSSBilling/FOSSBilling/pull/4790). The manifest’s 0.8.9 baseline alone does not provide these features.
- Both Manage TLDs and Manage Registrars permissions.

## Registrar adapter calls

Pricing Sync accepts a single suffix-list parameter. TLD Import only lists adapters that also accept the optional `$includeFields` parameter. It defaults to `false` so pricing requests skip registrant fields.

| Operation | Adapter call | Registrant fields |
| --- | --- | --- |
| Manual or scheduled pricing sync | `getTldPricing($tlds)` | Skip catalogue reads, downloads and conversion |
| Preview catalogue | `getTldPricing([], true)` | Request definitions for all available TLDs |
| Review selection | `getTldPricing($selectedTlds, true)` | Request definitions for selected TLDs only |

The flag controls registrant fields only. Registration periods, transfer code requirements and redemption fees remain available independently. See the [adapter contract and return format](UPSTREAM-TLD-PRICING.md#calls).

## Workflow

1. Open Extensions → TLD Import. Choose a source registrar and a pricing rule for new TLDs. Every selected TLD is assigned to that registrar, including existing TLDs currently assigned elsewhere.
2. Preview the full catalogue from the selected adapter. The importer has no fallback to the old built-in price providers. The preview lasts 30 minutes. Changing the form requires a fresh preview.
3. Select individual rows, a page of 25, or all eligible rows. Selections persist across pages. Missing registration or renewal prices and multi-year totals block new creation. A missing transfer price disables transfers for the new TLD. An explicit zero enables free transfers.
4. Review requests updated quotes for selected suffixes only. A missing quote, changed cost, currency or pricing term requires a new preview. Some adapters fetch detailed terms individually, so large selections can be slow. Restoration estimates use the selected pricing rule and are never written by the importer. Back to selection restores the cached catalogue and checked rows without a registrar call. Generating a fresh preview resets the selection.
5. Select **Activate all new TLDs on import** to enable every new TLD across all reviewed pages during creation. Leave it unchecked to create them disabled. Import the reviewed batch. The module rechecks local state and uses the admin TLD APIs in a database transaction. Matching field keys are updated, new keys appended, and unrelated fields retained. Existing prices and activation states are preserved. Check periods, transfer requirements and any translation warnings before enabling new TLDs.

## Registration settings

New TLDs use the registration periods supplied by the adapter. If none are supplied, core defaults to a one-year minimum with no fixed list of permitted periods. The transfer code requirement is a boolean. Missing or null values default to No. Existing TLD settings are preserved.

Each registrar plugin manages its own field catalogue and supplies definitions in `registration.additional_fields`. TLD Import merges definitions by key, including fields supplied only during review. If the preview contains no definitions, the importer displays a warning. Individual and bulk imports remain available and existing fields are preserved.

### Registrar catalogue storage

The [recommended storage location](UPSTREAM-TLD-PRICING.md#storing-downloaded-field-catalogues) for downloaded field catalogues is `PATH_DATA/registrar/<adapter>/`. The registrar plugin needs write access to its directory. Clearing FOSSBilling's cache leaves these files intact. Refreshing a catalogue does not change existing TLDs until you review and import them again.

## Multi-year pricing

TLD Import supports multi-year registration periods. It cannot import a separate price for each period because FOSSBilling core calculates the total from the first-year registration price plus the renewal price for each additional year.

Creating a TLD requires a one-year quote (`price_years = 1`), even when the minimum registration period is longer. If the registrar supplies only a multi-year total, the importer blocks creation because the total alone does not establish the first-year and renewal prices.

## Focused tests

From the core development checkout, set `DOMAINPRICING_ROOT` to the Domain Pricing Sync module directory and run one test file at a time.

```sh
export DOMAINPRICING_ROOT=/path/to/Domainpricing
php src/vendor/bin/pest --test-directory=../tests --configuration phpunit.xml.dist --do-not-cache-result /path/to/Domainimport/tests/Unit/ImportTest.php
```

The other focused files are `ServiceTest.php`, `TemplateTest.php` and `AdapterTest.php`. The adapter test loads both extensions and supplies a fake registrar. These tests use fixtures and mocks.

## License

This project is licensed under the [MIT License](LICENSE).
