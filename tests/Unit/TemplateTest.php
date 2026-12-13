<?php

declare(strict_types=1);

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

test('paginates the catalogue and review after 25 rows', function (): void {
    $twig = new Environment(new ArrayLoader([
        'layout_default.html.twig' => '{% block content %}{% endblock %}',
        'import' => file_get_contents(dirname(__DIR__, 2) . '/templates/admin/mod_domainimport_index.html.twig'),
    ]), ['strict_variables' => true]);
    foreach (['api_url', 'trans', 'url'] as $name) {
        $twig->addFilter(new TwigFilter($name, static fn ($value) => $value));
    }
    $twig->addFunction(new TwigFunction('fb_api_form', static fn () => ''));
    $registrars = [['id' => 1, 'name' => 'Sample', 'registrar' => 'Netim', 'test_mode' => false]];
    expect($twig->render('import', ['registrars' => $registrars, 'preview' => null]))->toContain('Preview catalogue', 'Gross margin (% of sale price)', 'Markup (% of cost)', 'Fixed markup in billing currency', '0.01 increment')->not->toContain('name="assign"');
    expect($twig->render('import', ['registrars' => $registrars, 'preview' => null, 'preview_requested' => true]))
        ->toContain('could not be loaded');
    $row = ['new' => true, 'tld' => '.example', 'blocked' => null, 'registrar' => null, 'payload' => ['periods' => '2,4', 'require_transfer_code' => false],
        'currency' => 'EUR', 'prices' => ['price_registration' => ['cost' => 40.2, 'sale' => 39.49]],
        'restore' => ['restore_cost' => 74.1, 'currency' => 'EUR', 'restore_price' => 80.0], 'changes' => [], 'known' => true, 'missing' => []];
    $required = $row;
    $row['catalogue_registration'] = ['additional_fields' => [['key' => 'registry_id']]];
    $required['known'] = false;
    $required['payload']['require_transfer_code'] = true;
    $rows = array_fill(0, 26, $row);
    $rows[1] = $required;
    foreach ([false, true] as $review) {
        $preview = ['id' => 'abc', 'account' => 1, 'review' => $review, 'name' => 'Sample', 'base' => 'EUR', 'test' => false,
            'selected' => ['.example' => true], 'rejected' => ['registrar' => ['*.example', null], 'local' => [42]], 'rows' => $rows];
        $html = $twig->render('import', compact('registrars', 'preview'));
        if ($review) {
            expect($html)->toContain('Activate all new TLDs on import (26)', 'name="activate_new" value="1"')
                ->not->toContain('name="activate_new" value="1" checked');
            expect($html)->toContain('Years · 2, 4', 'Require transfer code · No', 'Require transfer code · Yes')->not->toContain('Check unknown settings');
        }
        expect($html)->toContain('40.20 EUR', '74.10 EUR', '80.00 EUR', 'No field definitions supplied')
            ->and(str_contains($html, 'Back to selection'))->toBe($review)
            ->and(str_contains($html, 'Verify registrar adapter'))->toBe(!$review)
            ->and(str_contains($html, 'value=".example" checked'))->toBe(!$review);
        expect(str_contains($html, 'name="activate_new"'))->toBe($review);
        expect(str_contains($html, '*.example'))->toBe(!$review)
            ->and(str_contains($html, 'Catalogue IDs'))->toBe(!$review)
            ->and(substr_count($html, '<tr data-tld '))->toBe(26)
            ->and(substr_count($html, '<tr data-tld hidden'))->toBe(1)
            ->and(substr_count($html, 'type="checkbox" class'))->toBe($review ? 1 : 26);
    }

    $selection = array_replace($preview, ['review' => false, 'rows' => [$required, array_replace($row, ['catalogue_registration' => ['additional_fields' => []]])]]);
    $warning = 'No additional registrant fields were detected';
    expect($twig->render('import', compact('registrars') + ['preview' => $selection]))
        ->toContain($warning, 'Select all pages')->not->toContain('Verify registrar adapter');
    $selection['rows'] = array_fill(0, 25, $required);
    $selection['rows'][] = $row;
    expect($twig->render('import', compact('registrars') + ['preview' => $selection]))->not->toContain($warning);

    $existing = array_replace($row, ['new' => false, 'active' => false]);
    $preview['rows'] = [$existing];
    expect($twig->render('import', compact('registrars', 'preview')))->not->toContain('name="activate_new"');
    $preview['rows'][] = array_replace($row, ['payload' => ['require_transfer_code' => false]]);
    expect($twig->render('import', compact('registrars', 'preview')))
        ->toContain('Activate all new TLDs on import (1)', 'Minimum term · 1 year')
        ->not->toContain('New TLDs with unknown registration periods', 'Check periods before activation', 'Years · Unknown');
    $preview['rows'][1]['payload']['allow_transfer'] = false;
    foreach ([false, true] as $review) {
        $preview['review'] = $review;
        expect(substr_count($twig->render('import', compact('registrars', 'preview')), 'Transfers disabled'))->toBe(1);
    }
});
