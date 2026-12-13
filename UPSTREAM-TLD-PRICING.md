# Registrar TLD pricing without core changes

## Purpose

Let TLD Import and Domain Pricing Sync consume the same catalogue from any configured registrar account that supports pricing. The adapter owns authentication, test mode, remote calls and translation of provider-specific data. The extensions own their respective selection, pricing and write policies.

The [WHMCS TLD & Pricing Sync specification](https://developers.whmcs.com/domain-registrars/tld-pricing-sync) is the model for the capability. Its PHP modules return WHMCS objects. FOSSBilling adapters would expose equivalent data through an optional public method. Supporting WHMCS alone does not make an installed adapter discoverable.

## Adapter convention

Domain Pricing Sync provides a single discovery and quote service to both extensions. TLD Import already depends on it. No core patch, shared base class change or cross-module adapter dependency is required.

1. Obtain configured `TldRegistrar` entities through Doctrine. Resolve each account through the existing public `Servicedomain` service method `registrarGetRegistrarAdapter($account)`. Core supplies account configuration, the logger and test mode.
2. Pricing Sync requires a public `getTldPricing(array $tlds = []): array` method. TLD Import also requires the optional second parameter shown below. A magic `__call()` handler alone must not qualify. Discovery must not invoke the pricing method. Isolate unavailable adapters so one broken account does not prevent other accounts from being listed.
3. Return only account ID, display name, adapter name and test mode. On a pricing request, recheck permissions and resolve the selected account again. Keep credentials and raw responses inside the adapter.
4. Validate the returned quotes against the contract below. Method discovery alone cannot guarantee a compatible response.

The following signature documents the adapter method. Adapters do not have to implement a new interface.

```php
abstract class ExamplePricingAdapter extends Registrar_AdapterAbstract
{
    /**
     * @param list<string> $tlds
     * @param bool $includeFields Load registrant field definitions for TLD Import.
     * @return array<string, array{
     *     currency: string,
     *     prices: array{
     *         price_registration: ?float,
     *         price_renew: ?float,
     *         price_transfer: ?float
     *     },
     *     price_years: int,
     *     registration?: array{
     *         years: ?list<int>,
     *         require_transfer_code: bool,
     *         additional_fields?: list<array<string, mixed>>,
     *         additional_fields_blocked?: bool,
     *         missing_translations?: list<string>
     *     },
     *     redemption?: array{
     *         currency: string,
     *         renewal_grace_days: ?int,
     *         grace_cost: ?float,
     *         redemption_days: ?int,
     *         restore_cost: ?float
     *     }
     * }>
     */
    abstract public function getTldPricing(array $tlds = [], bool $includeFields = false): array;
}
```

## Calls

- `$tlds` controls scope. An empty array requests the full catalogue. A non-empty array requests only the listed suffixes. Callers must handle an empty user selection before calling the adapter.
- `$includeFields` controls field processing independently of scope. Manual and scheduled pricing sync pass only the suffix list, leaving `$includeFields` at its default of `false` when supported. Skip field catalogue reads, downloads, writes and conversion. Pricing Sync skips validation of `registration.additional_fields`, `registration.additional_fields_blocked` and `registration.missing_translations` in this mode.
- TLD Import requests `getTldPricing([], true)` for preview and, for example, `getTldPricing(['.com', '.co.uk'], true)` for review. Include available definitions and field diagnostics. Expensive per-TLD lookups can wait until review.
- These calls must not modify registrar records. A failed request raises a sanitised exception. A missing requested quote must be reported and skipped or re-previewed before writing.

## Example detailed quote

```php
[
    '.example' => [
        'currency' => 'EUR',
        'prices' => [
            'price_registration' => 12.50,
            'price_renew' => 13.00,
            'price_transfer' => 0.00,
        ],
        'price_years' => 1,
        'registration' => [
            'years' => [1, 2, 3, 5, 10],
            'require_transfer_code' => true,
            'additional_fields' => [
                ['key' => 'registry_id', 'label' => 'Registry ID', 'type' => 'text', 'required' => true],
            ],
        ],
        'redemption' => [
            'currency' => 'EUR',
            'renewal_grace_days' => 30,
            'grace_cost' => null,
            'redemption_days' => 30,
            'restore_cost' => 55.00,
        ],
    ],
];
```

## Data rules

- Key quotes by lowercase ASCII suffix with one leading dot. Preserve multi-label suffixes. Convert valid IDNs to Punycode. Report malformed or colliding keys without guessing their spelling or overwriting a quote.
- Costs are finite, non-negative registrar costs in the indicated uppercase ISO 4217 currency. Zero means free. Null means unavailable or unsupported. Never substitute a zero for a missing quote.
- When a transfer quote is missing, TLD Import creates the TLD with `allow_transfer = false` and supplies the numeric placeholder `price_transfer = 0` required by core. A quoted zero keeps transfers enabled. Existing transfer settings are preserved.
- WHMCS quotes costs for the minimum term. `price_years` identifies the actual quoted term in years, independently of the allowed registration periods. Until the extensions support multi-year cost conversion, flag quotes other than one year and prevent automatic price writes. Never silently treat a multi-year total as an annual cost.
- Expand minimum, maximum and step or provider-specific ranges into a sorted, unique list of positive years. The first value supplies core's minimum. Unknown periods stay null. Do not invent a ten-year range.
- The transfer flag controls checkout enforcement. True requires a code. False, null and missing values leave the field optional. Netim maps `HasEppCode` 1 to true and 0 to false.
- Grace and restoration amounts are separate fees. Their currency may differ from the base quote. Preserve zero days and zero costs.

## Registrant fields for TLD Import

Plugins supporting TLD Import must provide the registrant requirements for each TLD they offer for import. Pricing Sync alone does not require field definitions.

- Return required definitions in `registration.additional_fields` using the FOSSBilling core field schema, either in the catalogue or when the selected TLD is reviewed. The plugin owns sourcing, updating and converting these definitions, including any reused WHMCS data.
- If no extra fields apply, an empty list is sufficient. Omitting the key means no data was supplied. Neither case deletes existing fields.
- A missing catalogue file must not block import. Use the last usable definitions if available, otherwise omit `registration.additional_fields`. Reserve `registration.additional_fields_blocked` for a known problem with an individual TLD, such as an ambiguous field reference.
- Use stable field keys across imports. TLD Import updates matching definitions and preserves unrelated fields. At registration, the plugin must map the collected values back to the registrar’s request parameters.

TLD Import does not load WHMCS field files or install definitions when the plugin is enabled. It saves definitions when the administrator imports the reviewed TLDs.

### Storing downloaded field catalogues

Plugins that download a catalogue should keep the last usable copy and any refresh lock in `PATH_DATA/registrar/<adapter>/`. Use the adapter's lowercase identifier for the directory name. FOSSBilling's **Clear Cache** operation removes the entire `PATH_CACHE` directory, including any plugin subdirectories.

The plugin manages downloads, validation and refresh timing. Replace the stored catalogue only after validating the new copy. Return the converted definitions in `registration.additional_fields`. TLD Import does not need access to the file or its path.

For example, Netim stores `netim-fields.json` and `netim-fields.json.lock` under `PATH_DATA/registrar/netim/`. It downloads the catalogue on first use and checks for a new release on the first request for fields after seven days. After a failed refresh it keeps the last usable copy and waits an hour before retrying. If no copy is available, import proceeds without field definitions.

## Migration and verification

1. Agree the optional method signature and quote format. Core remains unchanged.
2. Implement the first adapter using Netim's existing SOAP client. Exercise catalogue and selected calls with fixtures, including IDNs, unknown settings and nonconsecutive periods.
3. Implement discovery in Domain Pricing Sync and have TLD Import use that service. Test that discovery makes no pricing requests and that unsupported adapters still load. Replace provider-specific names, credential access and parsing with the shared quote structure. Keep pricing calculations in Domain Pricing Sync.
4. Verify parity for every supported adapter before retiring its existing provider. Explicitly report accounts whose adapter lacks the capability. Verify existing schedules and registrar assignments remain intact.

Both extensions now use the shared pricing service. Deployment and live adapter parity checks remain outstanding.
