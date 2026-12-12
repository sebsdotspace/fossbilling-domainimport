# Registrar TLD pricing without core changes

## Purpose

Let TLD Import and Domain Pricing Sync consume the same catalogue from any configured registrar account that supports pricing. The adapter owns authentication, test mode, remote calls and translation of provider-specific data. The extensions own their respective selection, pricing and write policies.

The [WHMCS TLD & Pricing Sync specification](https://developers.whmcs.com/domain-registrars/tld-pricing-sync) is the model for the capability. Its PHP modules return WHMCS objects. FOSSBilling adapters would expose equivalent data through an optional public method. Supporting WHMCS alone does not make an installed adapter discoverable.

## Adapter convention

Domain Pricing Sync provides a single discovery and quote service to both extensions. TLD Import already depends on it. No core patch, shared base class change or cross-module adapter dependency is required.

1. Obtain configured `TldRegistrar` entities through Doctrine. Resolve each account through the existing public `Servicedomain` service method `registrarGetRegistrarAdapter($account)`. Core supplies account configuration, the logger and test mode.
2. Check for an explicitly declared, callable method. A magic `__call()` handler alone must not qualify. Discovery must not invoke the pricing method. Isolate unavailable adapters so one broken account does not prevent other accounts from being listed.
3. Return only account ID, display name, adapter name and test mode. On a pricing request, recheck permissions and resolve the selected account again. Keep credentials and raw responses inside the adapter.
4. Validate the returned quotes against the contract below. Method discovery alone cannot guarantee a compatible response.

```php
$adapter = $di['mod_service']('Servicedomain')->registrarGetRegistrarAdapter($account);
$supported = method_exists($adapter, 'getTldPricing')
    && is_callable([$adapter, 'getTldPricing']);
```

The following signature documents the adapter method. Adapters do not have to implement a new interface.

```php
abstract class ExamplePricingAdapter extends Registrar_AdapterAbstract
{
    /**
     * @param list<string> $tlds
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
     *         additional_fields?: list<array<string, mixed>>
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
    abstract public function getTldPricing(array $tlds = []): array;
}
```

## Calls

- `getTldPricing()` returns the full available catalogue. Omit expensive optional details when the provider requires individual requests.
- `getTldPricing(['.com', '.co.uk'])` returns only those quotes, including available details. TLD Import calls this at review. Pricing Sync can request configured suffixes directly. An empty selection must be handled by the caller before invoking the method.
- Both calls are read-only. A failed request raises a sanitised exception. A missing requested quote must be reported and skipped or re-previewed before writing.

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
- WHMCS quotes costs for the minimum term. `price_years` identifies the actual quoted term in years, independently of the allowed registration periods. Until the extensions support multi-year cost conversion, flag quotes other than one year and prevent automatic price writes. Never silently treat a multi-year total as an annual cost.
- Expand minimum, maximum and step or provider-specific ranges into a sorted, unique list of positive years. The first value supplies core's minimum. Unknown periods stay null. Do not invent a ten-year range.
- The transfer flag controls checkout enforcement. True requires a code. False, null and missing values leave the field optional. Netim maps `HasEppCode` 1 to true and 0 to false.
- Grace and restoration amounts are separate fees. Their currency may differ from the base quote. Preserve zero days and zero costs.
- Registrant definitions are an optional FOSSBilling extension to the WHMCS model. Use the core field schema. Omitted definitions mean no data. Merge by key and never infer deletion from absence.

## Migration and verification

1. Agree the optional method signature and quote format. Core remains unchanged.
2. Implement the first adapter using Netim's existing SOAP client. Exercise catalogue and selected calls with fixtures, including IDNs, unknown settings and nonconsecutive periods.
3. Implement discovery in Domain Pricing Sync and have TLD Import use that service. Test that discovery makes no pricing requests and that unsupported adapters still load. Replace provider-specific names, credential access and parsing with the shared quote structure. Keep pricing calculations in Domain Pricing Sync.
4. Verify parity for every supported adapter before retiring its existing provider. Explicitly report accounts whose adapter lacks the capability. Verify existing schedules and registrar assignments remain intact.

Both extensions now use the shared pricing service. Deployment and live adapter parity checks remain outstanding.
