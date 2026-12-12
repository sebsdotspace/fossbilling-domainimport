<?php

declare(strict_types=1);

use Box\Mod\Domainimport\ImportPlan;
use Box\Mod\Domainimport\Service;
use Doctrine\DBAL\Connection;
use FOSSBilling\Core\Exception\InformationException;
use Pimple\Container;

require_once dirname(__DIR__, 2) . '/ImportPlan.php';
require_once dirname(__DIR__, 2) . '/Service.php';

test('rechecks the catalogue and submits only reviewed payloads', function (string $scenario): void {
    $account = ['id' => 5, 'name' => 'Test', 'registrar' => 'Netim', 'test_mode' => true, 'config' => '{}'];
    $current = ['tld' => '.existing', 'id' => 20];
    $new = ['tld' => '.new', 'tld_registrar_id' => 5, 'active' => false, 'price_registration' => 10, 'price_transfer' => 0, 'price_renew' => 12];
    $success = in_array($scenario, ['success', 'required', 'unsupported', 'activate'], true);
    if (in_array($scenario, ['required', 'unsupported'], true)) {
        $new['require_transfer_code'] = $scenario === 'required';
    }
    $update = ['tld' => '.existing', 'tld_registrar_id' => 5];
    $plan = [
        'account' => 5, 'version' => ImportPlan::version($account), 'id' => 'id', 'review' => true,
        'expires' => time() + 60, 'base' => 'EUR', 'rates' => [],
        'rows' => [
            '.new' => ['new' => true, 'payload' => $new, 'version' => ImportPlan::version(null)],
            '.existing' => ['new' => false, 'payload' => $update, 'version' => ImportPlan::version($current)],
        ],
    ];
    $db = Mockery::mock(Connection::class);
    $db->shouldReceive('transactional')->once()->andReturnUsing(static fn ($fn) => $fn());
    $db->shouldReceive('fetchAssociative')->once()->andReturn($account);
    $db->shouldReceive('fetchAllAssociative')->once()->andReturn($scenario === 'stale' ? [$current, $new + ['id' => 21]] : [$current]);
    $em = Mockery::mock();
    $em->shouldReceive('getConnection')->andReturn($db);
    $em->shouldNotReceive('find', 'flush');
    $staff = Mockery::mock();
    foreach (['manage_tlds', 'manage_registrars'] as $permission) {
        $staff->shouldReceive('checkPermissionsAndThrowException')->once()->with('servicedomain', $permission);
    }
    $currency = Mockery::mock();
    $currency->shouldReceive('getCurrencyRepository->findDefault->getCode')->andReturn('EUR');
    $pricing = Mockery::mock();
    $pricing->shouldReceive('getRegistrars')->andReturn([$account]);
    $domain = Mockery::mock();
    $domain->shouldReceive('normalizeTld')->andReturnArg(0);
    $session = Mockery::mock();
    $cache = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $cache->save($cache->getItem('domainimport.test')->set($plan));
    $session->shouldReceive('get')->andReturn('domainimport.test');
    $session->shouldReceive('delete')->times($success ? 1 : 0);
    $api = Mockery::mock();
    if ($scenario === 'activate') {
        $new['active'] = true;
    }
    $api->shouldReceive('servicedomain_tld_create')->times($scenario === 'stale' ? 0 : 1)->with($new)->andReturn($scenario === 'failed' ? false : 1);
    $api->shouldReceive('servicedomain_tld_update')->times($success ? 1 : 0)->with($update)->andReturn(true);
    $di = new Container();
    $di['session'] = $session;
    $di['cache'] = $cache;
    $di['em'] = $em;
    $di['api_admin'] = $api;
    $di['mod_service'] = $di->protect(static fn ($name) => match ($name) {
        'Staff' => $staff,
        'Currency' => $currency,
        'Servicedomain' => $domain,
        'Domainpricing' => $pricing,
    });
    $service = new Service();
    $service->setDi($di);
    if ($success) {
        if ($scenario === 'activate') {
            $service->apply('id', true);
        } else {
            $service->apply('id');
        }
        $api->shouldHaveReceived('servicedomain_tld_update')->once();
    } else {
        expect(fn () => $service->apply('id'))->toThrow(InformationException::class);
    }
})->with(['success', 'stale', 'failed', 'required', 'unsupported', 'activate']);

test('keeps a large preview out of the session and reloads it on the next request', function (): void {
    $di = new Container();
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $session = new Symfony\Component\HttpFoundation\Session\Session(new Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage());
    $di['session'] = $session;
    $service = new Service();
    $service->setDi($di);
    $plan = ['expires' => time() + 1800, 'rows' => []];
    for ($i = 0; $i < 1500; ++$i) {
        $plan['rows']['.test' . $i] = ['version' => hash('sha256', (string) $i)];
    }
    (new ReflectionMethod($service, 'savePreview'))->invoke($service, $plan);
    expect(strlen(serialize($session->all())))->toBeLessThan(128);
    $next = new Service();
    $next->setDi($di);
    expect($next->getPreview())->toBe($plan);
    $di['cache']->clear();
    expect($next->getPreview())->toBeNull();
});

test('returns to cached selection and invalidates the previous review without fetching prices', function (): void {
    $di = new Container();
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $session = Mockery::mock();
    $key = 'domainimport.review';
    $session->shouldReceive('get')->andReturnUsing(function () use (&$key) {
        return $key;
    });
    $session->shouldReceive('delete')->once();
    $session->shouldReceive('set')->once()->andReturnUsing(function ($name, $value) use (&$key): void {
        $key = $value;
    });
    $di['session'] = $session;
    $staff = Mockery::mock();
    $staff->shouldReceive('checkPermissionsAndThrowException')->times(4);
    $di['mod_service'] = $di->protect(static fn ($name) => match ($name) {
        'Staff' => $staff,
    });
    $plan = [
        'id' => 'review', 'review' => true, 'expires' => time() + 60,
        'rows' => ['.b' => ['tld' => '.b']], 'remaining' => ['.a' => ['tld' => '.a']],
    ];
    $di['cache']->save($di['cache']->getItem($key)->set($plan));
    $service = new Service();
    $service->setDi($di);
    $service->back('review');
    $selection = $service->getPreview();
    expect($selection['review'])->toBeFalse()
        ->and($selection['id'])->not->toBe('review')
        ->and($selection['expires'])->toBe($plan['expires'])
        ->and($selection['selected'])->toBe(['.b' => true])
        ->and(array_keys($selection['rows']))->toBe(['.a', '.b']);
    expect(fn () => $service->apply('review'))->toThrow(InformationException::class);
});

test('prices restoration in billing currency without adding a write field', function (): void {
    require_once getenv('DOMAINPRICING_ROOT') . '/Pricing.php';
    $service = new Service();
    $method = new ReflectionMethod($service, 'priceRestoration');
    $rates = ['EUR' => 0.5];
    $row = ['restore' => ['currency' => 'EUR', 'restore_cost' => 10.0], 'payload' => []];
    $method->invokeArgs($service, [&$row, &$rates, ['margin', 20.0, '99']]);
    expect($row['restore']['restore_price'])->toBe(6.99)->and($row['payload'])->toBe([]);
});

test('admin import requires an explicit activation choice to enable new TLDs', function (): void {
    require_once dirname(__DIR__, 2) . '/Api/Admin.php';
    $api = new Box\Mod\Domainimport\Api\Admin();
    $service = Mockery::mock();
    $service->shouldReceive('apply')->once()->with('default', false);
    $service->shouldReceive('apply')->once()->with('enabled', true);
    $api->setService($service);
    expect($api->apply(['preview_id' => 'default']))->toBeTrue()
        ->and($api->apply(['preview_id' => 'enabled', 'activate_new' => '1']))->toBeTrue()
        ->and(fn () => $api->apply(['preview_id' => 'invalid', 'activate_new' => 'false']))->toThrow(InformationException::class);
});
