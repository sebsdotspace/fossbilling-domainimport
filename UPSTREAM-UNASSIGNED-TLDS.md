# Allow disabled TLD creation without a registrar

This is an optional upstream proposal. TLD Import always assigns the source registrar and does not depend on this change.

## Use case

An administrator may use a registrar's catalogue to prepare TLDs for review without committing to that registrar for fulfilment. The source account and the eventual assignment are independent.

## Proposed core change

- In `Servicedomain/Api/Admin.php`, remove `tld_registrar_id` from the unconditional required parameters of `tld_create`. Keep the permission, duplicate and price checks.
- In `Servicedomain/Service.php`, allow an omitted or null registrar only when the caller explicitly disables the new TLD. Active remains the default and requires a registrar.
- Resolve and validate every supplied registrar as before. An unknown ID must fail even for disabled TLDs.
- The Doctrine relationship already accepts null. No schema change is expected. No change to update or activation behaviour is included.

## Verification

Exercise omitted and null IDs on disabled creation, missing IDs on active and default creation, unknown IDs, and normal assigned creation. Before release, verify the admin API through the dispatcher and confirm the catalogue can display and later assign the disabled entry.
