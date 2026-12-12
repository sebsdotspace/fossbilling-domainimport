<?php

declare(strict_types=1);

namespace Box\Mod\Domainimport;

use Box\Mod\Domainpricing\Pricing;
use Box\Mod\Servicedomain\TldFieldDefinitions;
use Doctrine\DBAL\Connection;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Exception\InformationException;
use Pimple\Container;

final class Service implements InjectionAwareInterface
{
    private const SESSION = 'domainimport_preview_v6';
    private const CATALOGUE_HASH = 'b85a30269c3a6b2e2f1bfabbe176cb5d28c619c2b1e84913bcc085fd8de44af9';

    private Container $di;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): Container
    {
        return $this->di;
    }

    public function checkAccess(): void
    {
        $staff = $this->di['mod_service']('Staff');
        $staff->checkPermissionsAndThrowException('servicedomain', 'manage_tlds');
        $staff->checkPermissionsAndThrowException('servicedomain', 'manage_registrars');
    }

    public function getRegistrars(): array
    {
        $pricing = $this->di['mod_service']('Domainpricing');
        if (!is_callable([$pricing, 'getTldPricing'])) {
            throw new InformationException('Update Domain Pricing Sync to a version that supports registrar adapter pricing.');
        }

        return $pricing->getRegistrars();
    }

    public function getPreview(): ?array
    {
        $key = $this->di['session']->get(self::SESSION);
        if (!is_string($key)) {
            return null;
        }
        $plan = $this->di['cache']->getItem($key)->get();

        return is_array($plan) && $plan['expires'] > time() ? $plan : null;
    }

    private function savePreview(array $plan): void
    {
        $key = 'domainimport.' . bin2hex(random_bytes(16));
        $item = $this->di['cache']->getItem($key);
        $ttl = $plan['expires'] - time();
        if ($ttl <= 0 || !$this->di['cache']->save($item->set($plan)->expiresAfter($ttl))) {
            throw new InformationException('Could not save the TLD preview. Check the application cache and retry.');
        }
        $this->clearPreview();
        $this->di['session']->set(self::SESSION, $key);
    }

    private function clearPreview(): void
    {
        $key = $this->di['session']->get(self::SESSION);
        if (is_string($key)) {
            $this->di['session']->delete(self::SESSION);
            $this->di['cache']->deleteItem($key);
        }
    }

    private function db(): Connection
    {
        return $this->di['em']->getConnection();
    }

    private function account(int $id): array
    {
        $row = $this->db()->fetchAssociative('SELECT id, name, registrar, test_mode, config FROM tld_registrar WHERE id = ?', [$id]);
        if (!$row || !in_array($id, array_map('intval', array_column($this->getRegistrars(), 'id')), true)) {
            throw new InformationException('Choose a supported registrar account.');
        }

        // Detect account changes without caching or decoding registrar credentials.
        $row['version'] = ImportPlan::version($row);
        unset($row['config']);

        return $row;
    }

    private function existing(array &$rejected): array
    {
        $rows = [];
        $domain = $this->di['mod_service']('Servicedomain');
        foreach ($this->db()->fetchAllAssociative('SELECT * FROM tld ORDER BY id') as $row) {
            $key = ImportPlan::normalizeSuffix([$domain, 'normalizeTld'], (string) $row['tld'], $rejected, (int) $row['id']);
            if ($key === null) {
                continue;
            }
            if (isset($rows[$key])) {
                throw new InformationException('Multiple existing TLDs have the same normalized name.');
            }
            $rows[$key] = $row;
        }

        return $rows;
    }

    private function definitions(): array
    {
        $file = __DIR__ . '/netim-fields.json';
        $json = is_readable($file) ? file_get_contents($file) : false;
        if ($json === false || hash('sha256', $json) !== self::CATALOGUE_HASH) {
            throw new InformationException('Prepare the verified Netim field catalogue before importing.');
        }

        return json_decode($json, true, 64, JSON_THROW_ON_ERROR);
    }

    private function priceRestoration(array &$row, array &$rates, array $rule): void
    {
        $cost = $row['restore']['restore_cost'] ?? null;
        if ($cost === null) {
            return;
        }
        $code = $row['restore']['currency'] ?? null;
        if (!is_string($code) || !preg_match('/^[A-Z]{3}$/D', $code)
            || (!is_float($cost) && !is_int($cost)) || !is_finite($cost) || $cost < 0) {
            throw new InformationException('Invalid restoration cost or currency.');
        }
        $rates[$code] ??= $this->di['mod_service']('Currency')->toBaseCurrency($code, 1);
        if (!is_finite($rates[$code]) || $rates[$code] <= 0) {
            throw new InformationException('Configure a positive currency exchange rate.');
        }
        $row['restore']['restore_price'] = Pricing::calculate($cost * $rates[$code], ...$rule);
    }

    public function preview(int $id, string $type, float $markup, string $ending): void
    {
        $this->checkAccess();
        if (!class_exists(TldFieldDefinitions::class)) {
            throw new InformationException('This installation lacks configurable TLD fields.');
        }
        $rule = [$type, $markup, $ending];
        Pricing::validateRule(...$rule);
        $account = $this->account($id);
        $netim = strtolower($account['registrar']) === 'netim';
        $definitions = $netim ? $this->definitions() : [];
        $currency = $this->di['mod_service']('Currency');
        $base = $currency->getCurrencyRepository()->findDefault()?->getCode();
        if (!$base) {
            throw new InformationException('Configure a default currency first.');
        }
        $domain = $this->di['mod_service']('Servicedomain');
        $rejected = ['local' => [], 'registrar' => []];
        $existing = $this->existing($rejected);
        $rates = [];
        $rows = [];
        foreach ($this->di['mod_service']('Domainpricing')->getTldPricing($id) as $suffix => $quote) {
            $tld = ImportPlan::normalizeSuffix([$domain, 'normalizeTld'], (string) $suffix, $rejected);
            if ($tld === null) {
                continue;
            }
            $code = $quote['currency'] ?? '';
            if (isset($rows[$tld]) || !is_string($code) || !preg_match('/^[A-Z]{3}$/D', $code)) {
                throw new InformationException('Duplicate TLD or invalid registrar currency.');
            }
            $rates[$code] ??= $currency->toBaseCurrency($code, 1);
            if (!is_finite($rates[$code]) || $rates[$code] <= 0) {
                throw new InformationException('Configure a positive currency exchange rate.');
            }
            $row = ImportPlan::row($tld, $existing[$tld] ?? null, $definitions[$tld] ?? [], $quote, $rates[$code], $rule, $id);
            $this->priceRestoration($row, $rates, $rule);
            $row['catalogue_registration'] = $quote['registration'] ?? [];
            if (strlen($tld) > 64) {
                $row['blocked'] = 'TLD exceeds the catalogue column length';
            }
            $rows[$tld] = $row;
        }
        ksort($rows);
        $this->savePreview([
            'id' => bin2hex(random_bytes(16)),
            'expires' => time() + 1800,
            'account' => $id,
            'version' => $account['version'],
            'name' => $account['name'],
            'test' => (bool) $account['test_mode'],
            'netim' => $netim,
            'rule' => $rule,
            'base' => $base,
            'rates' => $rates,
            'rows' => $rows,
            'rejected' => $rejected,
            'review' => false,
        ]);
    }

    private function validate(array $plan, array $rows): array
    {
        $account = $this->account($plan['account']);
        $currency = $this->di['mod_service']('Currency');
        if ($plan['version'] !== $account['version'] || $plan['base'] !== $currency->getCurrencyRepository()->findDefault()?->getCode()) {
            throw new InformationException('Registrar or billing currency changed. Refresh the preview.');
        }
        foreach ($plan['rates'] as $code => $rate) {
            if ($rate !== $currency->toBaseCurrency($code, 1)) {
                throw new InformationException('Currency rates changed. Refresh the preview.');
            }
        }
        $rejected = ['local' => [], 'registrar' => []];
        $existing = $this->existing($rejected);
        foreach ($rows as $tld => $row) {
            if ($row['version'] !== ImportPlan::version($existing[$tld] ?? null)) {
                throw new InformationException('The TLD catalogue changed. Refresh the preview.');
            }
        }

        return $existing;
    }

    public function review(string $id, array $selected): void
    {
        $this->checkAccess();
        $plan = $this->getPreview();
        if ($plan && $plan['review']) {
            throw new InformationException('Return to selection before reviewing again.');
        }
        $rows = ImportPlan::select($plan, $id, $selected);
        $existing = $this->validate($plan, $rows);
        $quotes = $this->di['mod_service']('Domainpricing')->getTldPricing($plan['account'], array_keys($rows));
        $definitions = $plan['netim'] ? $this->definitions() : [];
        foreach ($rows as $tld => $preview) {
            $quote = $quotes[$tld] ?? null;
            if (!$quote || ImportPlan::quoteVersion($quote) !== $preview['quote_version']) {
                throw new InformationException('Registrar prices changed or are unavailable. Refresh the preview.');
            }
            // Merge fresh details with catalogue metadata, never with a previous review.
            $quote['registration'] = ($quote['registration'] ?? []) + $preview['catalogue_registration'];
            $row = ImportPlan::row(
                $tld,
                $existing[$tld] ?? null,
                $definitions[$tld] ?? [],
                $quote,
                $plan['rates'][$quote['currency']],
                $plan['rule'],
                $plan['account']
            );
            if ($row['blocked'] !== null) {
                throw new InformationException('A selected TLD is no longer eligible. Refresh the preview.');
            }
            $this->priceRestoration($row, $plan['rates'], $plan['rule']);
            $row['catalogue_registration'] = $preview['catalogue_registration'];
            $rows[$tld] = $row;
        }
        $plan['remaining'] = array_diff_key($plan['rows'], $rows);
        $plan['rows'] = $rows;
        $plan['review'] = true;
        $plan['id'] = bin2hex(random_bytes(16));
        $this->savePreview($plan);
    }

    public function back(string $id): void
    {
        $this->checkAccess();
        $plan = $this->getPreview();
        if (!$plan || !$plan['review'] || !isset($plan['remaining']) || !hash_equals($plan['id'], $id)) {
            throw new InformationException('The original catalogue is unavailable. Preview again.');
        }
        $plan['selected'] = array_fill_keys(array_keys($plan['rows']), true);
        $plan['rows'] += $plan['remaining'];
        unset($plan['remaining']);
        ksort($plan['rows']);
        $plan['review'] = false;
        $plan['id'] = bin2hex(random_bytes(16));
        $this->savePreview($plan);
    }

    public function apply(string $id, bool $activateNew = false): void
    {
        $this->checkAccess();
        $plan = $this->getPreview();
        if (!$plan || !$plan['review'] || !hash_equals($plan['id'], $id)) {
            throw new InformationException('Review the selected TLDs first.');
        }
        $this->db()->transactional(function () use ($plan, $activateNew): void {
            $this->validate($plan, $plan['rows']);
            $api = $this->di['api_admin'];
            foreach ($plan['rows'] as $row) {
                $data = $row['payload'];
                if ($row['new']) {
                    $data['active'] = $activateNew;
                    if (!$api->servicedomain_tld_create($data)) {
                        throw new InformationException('TLD creation failed.');
                    }
                } elseif (count($data) > 1 && !$api->servicedomain_tld_update($data)) {
                    throw new InformationException('TLD update failed.');
                }
            }
        });
        $this->clearPreview();
    }
}
