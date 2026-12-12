<?php

declare(strict_types=1);

namespace Box\Mod\Domainimport\Controller;

use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Http\App;
use Pimple\Container;

final class Admin implements InjectionAwareInterface
{
    private Container $di;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): Container
    {
        return $this->di;
    }

    public function fetchNavigation(): array
    {
        return ['subpages' => [[
            'location' => 'extensions',
            'label' => 'TLD Import',
            'index' => 2011,
            'uri' => $this->di['url']->adminLink('domainimport'),
            'class' => '',
        ]]];
    }

    public function register(App &$app): void
    {
        $app->get('/domainimport', 'get_index', [], static::class);
    }

    public function get_index(App $app): string
    {
        $this->di['is_admin_logged'];
        $service = $this->di['mod_service']('Domainimport');
        $service->checkAccess();

        return $app->render('mod_domainimport_index', [
            'registrars' => $service->getRegistrars(),
            'preview' => $service->getPreview(),
            'preview_requested' => $this->di['request']->query->has('catalogue'),
        ]);
    }
}
