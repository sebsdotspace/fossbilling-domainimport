We discussed using a JSON request body rather than traditional HTML form submission for the bulk TLD importer in FOSSBilling.

The idea was to:
- Keep the selected TLDs in a JavaScript array or set.
- Make selection independent of pagination.
- Provide a Select all option covering all 1,400+ available TLDs, not just the visible page.
- Submit the selected TLDs as a JSON array to the API.
PHP's max_input_vars applies to parsed GET, POST and cookie variables, but not to a raw JSON request body decoded with json_decode().

That means you could submit all 1,400+ TLDs, including multiple configuration fields per TLD, without having to increase max_input_vars.

You suspected FOSSBilling's existing API already supported JSON requests, so we wanted to reuse its existing mechanism rather than introduce another one.

We hadn't confirmed that last part against the source code yet.