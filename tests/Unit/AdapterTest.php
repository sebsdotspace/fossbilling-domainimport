<?php

declare(strict_types=1);

use Box\Mod\Domainimport\Service;
use Box\Mod\Domainpricing\Service as PricingService;
use Box\Mod\Servicedomain\Entity\TldRegistrar;
use Doctrine\DBAL\Connection;
use FOSSBilling\Core\Exception\InformationException;
use Pimple\Container;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

use function Tests\Helpers\setEntityId;

require_once dirname(__DIR__, 2) . '/Fields.php';
require_once dirname(__DIR__, 2) . '/ImportPlan.php';
require_once dirname(__DIR__, 2) . '/Service.php';
require_once getenv('DOMAINPRICING_ROOT') . '/Pricing.php';
require_once getenv('DOMAINPRICING_ROOT') . '/RegistrarPricing.php';
require_once getenv('DOMAINPRICING_ROOT') . '/Service.php';

test('catalogue and review share the adapter loader and recheck selected prices', function (string $scenario): void {
    $account = new TldRegistrar();
    setEntityId($account, 12);
    $account->setName('Test account');
    $account->setRegistrar('Example');
    $account->setTestMode(true);
    $adapter = new class {
        public array $requests = [];
        public array $catalogue = [];

        public function getTldPricing(array $tlds = [], bool $includeFields = false): array
        {
            $this->requests[] = [$tlds, $includeFields];

            return $this->catalogue;
        }
    };
    $quote = [
        'currency' => 'EUR', 'price_years' => 1,
        'prices' => ['price_registration' => 10.0, 'price_renew' => 12.0, 'price_transfer' => 0.0],
    ];
    $adapter->catalogue = ['.co.uk' => $quote, '.other' => $quote + ['registration' => ['additional_fields_blocked' => true]]];
    $db = Mockery::mock(Connection::class);
    $db->shouldReceive('fetchAssociative')->andReturn([
        'id' => 12, 'name' => 'Test account', 'registrar' => 'Example', 'test_mode' => true, 'config' => '{}',
    ]);
    $db->shouldReceive('fetchAllAssociative')->andReturn([]);
    $em = Mockery::mock();
    $em->shouldReceive('getConnection')->andReturn($db);
    $em->shouldReceive('getRepository->findBy')->andReturn([$account]);
    $em->shouldReceive('find')->with(TldRegistrar::class, 12)->andReturn($account);
    $domain = Mockery::mock(Box\Mod\Servicedomain\Service::class)->makePartial();
    $domain->shouldReceive('registrarGetRegistrarAdapter')->with($account)->andReturn($adapter);
    $currency = Mockery::mock();
    $currency->shouldReceive('getCurrencyRepository->findDefault->getCode')->andReturn('GBP');
    $currency->shouldReceive('toBaseCurrency')->with('EUR', 1)->andReturn(0.8);
    $staff = Mockery::mock();
    $staff->shouldReceive('checkPermissionsAndThrowException')->with('servicedomain', 'manage_tlds');
    $staff->shouldReceive('checkPermissionsAndThrowException')->with('servicedomain', 'manage_registrars');
    $di = new Container();
    $di['em'] = $em;
    $di['cache'] = new ArrayAdapter();
    $di['session'] = new class {
        private array $data = [];

        public function get(string $key): ?string
        {
            return $this->data[$key] ?? null;
        }

        public function set(string $key, string $value): void
        {
            $this->data[$key] = $value;
        }

        public function delete(string $key): void
        {
            unset($this->data[$key]);
        }
    };
    $pricing = new PricingService();
    $pricing->setDi($di);
    $di['mod_service'] = $di->protect(static fn ($name) => match ($name) {
        'Staff' => $staff,
        'Currency' => $currency,
        'Servicedomain' => $domain,
        'Domainpricing' => $pricing,
    });

    $import = new Service();
    $import->setDi($di);
    $import->preview(12, 'margin', 20.0, 'cent');
    $plan = $import->getPreview();
    expect(array_keys($plan['rows']))->toBe(['.co.uk', '.other'])
        ->and($plan['rows']['.other']['blocked'])->not->toBeNull()
        ->and($adapter->requests)->toBe([[[], true]]);
    $quote['registration'] = [
        'years' => [4, 2],
        'missing_translations' => ['company'],
        'require_transfer_code' => null,
        'additional_fields' => [['key' => 'company', 'type' => 'text', 'label' => 'Company']],
    ];
    $quote['redemption'] = ['currency' => 'EUR', 'restore_cost' => 25.0];
    if ($scenario === 'changed') {
        $quote['prices']['price_renew'] = 13.0;
    }
    $adapter->catalogue = $scenario === 'missing' ? [] : ['.co.uk' => $quote];
    if ($scenario !== 'success') {
        expect(fn () => $import->review($plan['id'], ['.co.uk']))->toThrow(InformationException::class, 'Registrar prices changed')
            ->and($import->getPreview()['review'])->toBeFalse();

        return;
    }
    $import->review($plan['id'], ['.co.uk']);
    $review = $import->getPreview();
    $row = $review['rows']['.co.uk'];
    expect($adapter->requests)->toBe([[[], true], [['.co.uk'], true]])
        ->and(array_keys($review['rows']))->toBe(['.co.uk'])
        ->and($row['payload']['periods'])->toBe('2,4')
        ->and($row['payload']['min_years'])->toBe(2)
        ->and($row['payload'])->toHaveKey('require_transfer_code')
        ->and($row['payload']['require_transfer_code'])->toBeFalse()
        ->and($row['missing'])->toBe(['company'])
        ->and($row['payload']['additional_fields'][0]['key'])->toBe('company')
        ->and($row['payload']['price_transfer'])->toBe(0.0)
        ->and($row['restore']['restore_price'])->toBe(25.0);
    $import->back($review['id']);
    expect($adapter->requests)->toHaveCount(2);
    unset($adapter->catalogue['.co.uk']['registration']);
    $import->review($import->getPreview()['id'], ['.co.uk']);
    expect($import->getPreview()['rows']['.co.uk']['payload'])->not->toHaveKeys(['periods', 'additional_fields']);
    expect($import->getPreview()['rows']['.co.uk']['payload']['require_transfer_code'])->toBeFalse();
})->with(['success', 'missing', 'changed']);
