<?php

declare(strict_types=1);

namespace Box\Mod\Domainimport\Api;

use FOSSBilling\Core\Api\AbstractApi;
use FOSSBilling\Core\Exception\InformationException;

final class Admin extends AbstractApi
{
    public function preview(array $data): bool
    {
        $id = filter_var($data['registrar_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $markup = filter_var($data['markup'] ?? null, FILTER_VALIDATE_FLOAT);
        if (!$id || $markup === false || !is_string($data['type'] ?? null) || !is_string($data['ending'] ?? null)) {
            throw new InformationException('Choose a registrar and pricing rule.');
        }

        $this->getService()->preview($id, $data['type'], $markup, $data['ending']);

        return true;
    }

    public function review(array $data): bool
    {
        $selected = $data['selected'] ?? null;
        if (is_string($selected)) {
            $selected = json_decode($selected, true);
        }
        if (!is_array($selected) || !is_string($data['preview_id'] ?? null)) {
            throw new InformationException('Select TLDs from a current preview.');
        }
        $this->getService()->review($data['preview_id'], $selected);

        return true;
    }

    public function back(array $data): bool
    {
        if (!is_string($data['preview_id'] ?? null)) {
            throw new InformationException('Choose a current review.');
        }
        $this->getService()->back($data['preview_id']);

        return true;
    }

    public function apply(array $data): bool
    {
        if (!is_string($data['preview_id'] ?? null)) {
            throw new InformationException('Review the selected TLDs first.');
        }
        $activate = $data['activate_new'] ?? false;
        if (!in_array($activate, [false, true, 0, 1, '0', '1'], true)) {
            throw new InformationException('Invalid activation setting.');
        }
        $this->getService()->apply($data['preview_id'], (bool) $activate);

        return true;
    }
}
