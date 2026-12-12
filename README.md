# FOSSBilling TLD Import

An admin extension for reviewing registrar catalogues, adding TLDs and updating registrant field definitions. No customer domains, orders, billing or scheduled imports are involved. Domain Pricing Sync remains responsible for existing selling prices.

## Requirements

- PHP 8.3+ and the adapter-aware build of Domain Pricing Sync. Older copies also report 0.1.0, so the importer checks for the shared `getTldPricing()` method at runtime.
- A configured registrar adapter with `public function getTldPricing(array $tlds = []): array`. Both extensions use Pricing Sync’s account discovery and quote validation. Install the updated adapter and Pricing Sync before enabling this build.
- Development core with configurable TLD fields, display notices, syntax hints and validation patterns from [PR #4790](https://github.com/FOSSBilling/FOSSBilling/pull/4790). The manifest’s 0.8.9 baseline alone does not provide these features.
- Both Manage TLDs and Manage Registrars permissions.

## Netim setup

Download the [Netim 2.14 archive](https://support.netim.com/download/additional_fields/additional_fields-2.14.zip) and run the following from the module root before packaging. The preparation command needs PHP Zip, Intl and Tokenizer.

```sh
php tools/prepare-netim.php /path/to/additional_fields-2.14.zip
```

The command verifies the archive SHA-256 and reads English translation tokens without executing the package. Include the locally generated `netim-fields.json` in the installed module. It is excluded from Git pending redistribution clearance. The importer checks its checksum. Review upstream changes before updating either pinned hash.

Netim's `|DOM` keys use the reserved prefix `netim-domain-` in core. Confirm the registrar adapter understands that convention and forwards the other field values before using these definitions on active TLDs. See [Netim integration notes](NETIM-FIELDS.md).

## Workflow

1. Open Extensions → TLD Import. Choose a source registrar and a pricing rule for new TLDs. Every selected TLD is assigned to that registrar, including existing TLDs currently assigned elsewhere.
2. Preview the full catalogue from the selected adapter. The importer has no fallback to the old built-in price providers. The preview lasts 30 minutes. Changing the form requires a fresh preview.
3. Select individual rows, a page of 25, or all eligible rows. Selections persist across pages. Missing prices and multi-year totals block new creation. A quoted free transfer remains zero.
4. Review requests updated quotes for selected suffixes only. A missing quote, changed cost, currency or pricing term requires a new preview. Some adapters fetch detailed terms individually, so large selections can be slow. Restoration estimates use the selected pricing rule and are never written by the importer. Back to selection restores the cached catalogue and checked rows without a registrar call. Generating a fresh preview resets the selection.
5. Select **Activate all new TLDs on import** to enable every new TLD across all reviewed pages during creation. Leave it unchecked to create them disabled. This includes TLDs using default registration periods. Import the reviewed batch. The module rechecks local state and uses the admin TLD APIs in a database transaction. Matching field keys are updated, new keys appended, and unrelated fields retained. Existing prices and activation states are preserved. Check periods, transfer requirements and any translation warnings before enabling new TLDs.

## Registration settings

Review uses the adapter’s exact registration years and minimum period for new TLDs. The transfer code requirement is a boolean. Missing or null values default to No. Netim maps `HasEppCode` 1 to Yes and 0 to No. Existing TLD settings are preserved.

Adapter field definitions are merged by key, including fields supplied only during review. Netim still uses its verified local catalogue when the adapter supplies no definitions. Invalid suffixes discarded inside a registrar adapter are only visible through its diagnostics.

## Focused tests

From the core development checkout, set `DOMAINPRICING_ROOT` to the Domain Pricing Sync module directory and run one test file at a time.

```sh
export DOMAINPRICING_ROOT=/path/to/Domainpricing
php src/vendor/bin/pest --test-directory=../tests --configuration phpunit.xml.dist --do-not-cache-result /path/to/Domainimport/tests/Unit/ImportTest.php
```

The other focused files are `ServiceTest.php`, `TemplateTest.php` and `AdapterTest.php`. The adapter test loads both extensions and supplies a fake registrar. These tests use fixtures and mocks.

## License

This project is licensed under the [MIT License](LICENSE).
