<?php

declare(strict_types=1);

use Box\Mod\Domainimport\Fields;
use Box\Mod\Domainimport\ImportPlan;
use FOSSBilling\Core\Exception\InformationException;

require_once dirname(__DIR__, 2) . '/Fields.php';
require_once dirname(__DIR__, 2) . '/ImportPlan.php';
require_once getenv('DOMAINPRICING_ROOT') . '/Pricing.php';

function importFixture(?array $current, int $registrarId = 7, array $fields = [], ?float $transfer = 0.0, array $registration = [], int $years = 1): array
{
    return ImportPlan::row('.example', $current, [
        'currency' => 'EUR',
        'price_years' => $years,
        'registration' => $registration + ['additional_fields' => $fields],
        'prices' => ['price_registration' => 10.0, 'price_renew' => 12.0, 'price_transfer' => $transfer],
    ], 0.5, ['fixed', 2.0, 'cent'], $registrarId);
}

test('new TLDs start disabled and distinguish free transfers from missing costs', function (): void {
    $row = importFixture(null);
    expect($row['payload'])->toBe([
        'tld' => '.example',
        'tld_registrar_id' => 7,
        'price_registration' => 7.0,
        'price_renew' => 8.0,
        'price_transfer' => 0.0,
        'active' => false,
        'require_transfer_code' => false,
    ])->and(importFixture(['tld_registrar_id' => null])['payload']['tld_registrar_id'])->toBe(7)
        ->and($row['prices']['price_transfer']['sale'])->toBe(0.0);
});

test('a missing transfer price disables transfers only for new TLDs', function (): void {
    $row = importFixture(null, transfer: null);
    expect($row['blocked'])->toBeNull()
        ->and($row['payload']['allow_transfer'])->toBeFalse()
        ->and($row['payload']['price_transfer'])->toBe(0.0)
        ->and($row['prices'])->not->toHaveKey('price_transfer')
        ->and($row['quote_version'])->not->toBe(importFixture(null)['quote_version'])
        ->and(importFixture(['tld_registrar_id' => 7], transfer: null)['payload'])->toBe(['tld' => '.example']);
});

test('free UK transfers remain available but registration and renewal prices are required', function (): void {
    $quote = ['currency' => 'GBP', 'price_years' => 1, 'prices' => [
        'price_registration' => 5.0, 'price_renew' => 5.0, 'price_transfer' => 0.0,
    ]];
    $plan = static fn (array $quote) => ImportPlan::row('.uk', null, $quote, 1.0, ['fixed', 2.0, 'cent'], 7);
    $row = $plan($quote);
    expect($row['blocked'])->toBeNull()
        ->and($row['payload']['price_transfer'])->toBe(0.0)
        ->and($row['payload']['allow_transfer'] ?? true)->toBeTrue();
    foreach (['price_registration', 'price_renew'] as $field) {
        $missing = $quote;
        unset($missing['prices'][$field]);
        expect($plan($missing)['blocked'])->toBe('Missing a required price');
    }
});

test('existing fields merge by key without changing prices, state or unrelated definitions', function (): void {
    $old = ['key' => 'ack', 'type' => 'checkbox', 'label' => 'Old', 'required' => false];
    $local = ['key' => 'local', 'label' => 'Keep', 'type' => 'text', 'required' => false];
    $current = ['active' => true, 'tld_registrar_id' => 8, 'additional_fields' => json_encode([$old, $local])];
    $fields = [array_replace($old, ['label' => 'Updated']), ['key' => 'notice', 'label' => 'Notice', 'type' => 'display']];
    $row = importFixture($current, fields: $fields);
    expect($row['changes'])->toBe(['ack' => 'updated', 'notice' => 'added'])
        ->and(array_keys($row['payload']))->toBe(['tld', 'tld_registrar_id', 'additional_fields'])
        ->and($row['payload']['additional_fields'][1])->toBe($local)
        ->and(Fields::merge($row['payload']['additional_fields'], $fields)['changes'])->toBe([])
        ->and(importFixture($current, 8)['payload'])->toBe(['tld' => '.example'])
        ->and(importFixture($current, 7)['payload'])->toBe(['tld' => '.example', 'tld_registrar_id' => 7]);
});

test('rejects expired, forged, repeated and blocked selections', function (): void {
    $plan = ['id' => 'abc', 'expires' => time() + 300, 'rows' => ['.example' => ['blocked' => null], '.bad' => ['blocked' => 'error']]];
    expect(ImportPlan::select($plan, 'abc', ['.example']))->toHaveCount(1);
    foreach ([[], ['.bad'], ['.other'], ['.example', '.example']] as $selection) {
        expect(fn () => ImportPlan::select($plan, 'abc', $selection))->toThrow(InformationException::class);
    }
    expect(fn () => ImportPlan::select($plan, 'xyz', ['.example']))->toThrow(InformationException::class);
    $plan['expires'] = time() - 1;
    expect(fn () => ImportPlan::select($plan, 'abc', ['.example']))->toThrow(InformationException::class);
});

test('isolates invalid suffixes while keeping valid and internationalized TLDs selectable', function (): void {
    $domain = new Box\Mod\Servicedomain\Service();
    $rejected = ['local' => [], 'registrar' => []];
    $valid = [];
    foreach (['com', 'e?', '*.example', 'bad..suffix', '<not a suffix>', '.co.uk', 'bücher'] as $suffix) {
        $tld = ImportPlan::normalizeSuffix([$domain, 'normalizeTld'], $suffix, $rejected);
        if ($tld !== null) {
            $valid[] = $tld;
        }
    }
    expect($valid)->toBe(['.com', '.co.uk', '.xn--bcher-kva'])
        ->and($rejected['registrar'])->toBe(['e? — possible character encoding issue', '*.example', 'bad..suffix', 'LESS-THAN SIGN (U+003C) at position 1 of 14'])
        ->and(ImportPlan::normalizeSuffix([$domain, 'normalizeTld'], '', $rejected, 42))->toBeNull()
        ->and($rejected['local'])->toBe([42]);
});

test('reports rejected suffix characteristics without disclosing arbitrary text', function (): void {
    $reject = static fn () => throw new InformationException('TLD is invalid.');
    $rejected = [];
    foreach (["é\u{00A0}x", "a\xff", '', str_repeat('a', 65), str_repeat('a', 257)] as $suffix) {
        ImportPlan::normalizeSuffix($reject, $suffix, $rejected);
    }
    expect($rejected['registrar'])->toBe([
        'NO-BREAK SPACE (U+00A0) at position 2 of 3',
        'Invalid UTF-8 (2 bytes)',
        'Empty suffix',
        'Long suffix (65 characters)',
        'Oversized suffix (257 bytes)',
    ]);
});

test('maps adapter registration metadata for new TLDs only', function (?bool $flag): void {
    $registration = ['years' => [2, 4, 6], 'require_transfer_code' => $flag];
    $payload = importFixture(null, registration: $registration)['payload'];
    expect($payload)->toHaveKey('require_transfer_code')
        ->and($payload['require_transfer_code'])->toBe($flag ?? false)
        ->and($payload['periods'])->toBe('2,4,6')
        ->and($payload['min_years'])->toBe(2)
        ->and(importFixture(['tld_registrar_id' => 7], registration: $registration)['payload'])->toBe(['tld' => '.example']);
})->with([[true], [false], [null]]);

test('multi-year totals cannot be written as annual prices', function (): void {
    $row = importFixture(null, years: 2);
    expect($row['blocked'])->toBe('A one-year quote is required')
        ->and($row['prices']['price_registration']['sale'])->toBeNull()
        ->and($row['payload'])->not->toHaveKey('price_registration')
        ->and(importFixture(['tld_registrar_id' => 7], years: 2)['blocked'])->toBeNull();
});
