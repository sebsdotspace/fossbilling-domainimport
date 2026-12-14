<?php

declare(strict_types=1);

namespace Box\Mod\Domainimport;

use Box\Mod\Domainpricing\Pricing;
use FOSSBilling\Core\Exception\InformationException;

final class ImportPlan
{
    public static function normalizeSuffix(callable $normalize, string $suffix, array &$rejected, ?int $localId = null): ?string
    {
        try {
            return $normalize($suffix);
        } catch (InformationException|\ValueError) {
            // Only expose short suffix-like labels, never arbitrary registrar response text.
            if ($localId !== null) {
                $rejected['local'][] = $localId;
            } else {
                $rejected['registrar'][] = self::describeRejectedSuffix($suffix);
            }

            return null;
        }
    }

    private static function describeRejectedSuffix(string $suffix): string
    {
        $bytes = strlen($suffix);
        if ($bytes === 0) {
            return 'Empty suffix';
        }
        if ($bytes > 256) {
            return sprintf('Oversized suffix (%d bytes)', $bytes);
        }
        if (preg_match('//u', $suffix) !== 1) {
            return sprintf('Invalid UTF-8 (%d bytes)', $bytes);
        }
        $length = mb_strlen($suffix, 'UTF-8');
        if (preg_match('/^(?=.{1,64}$)(?=.*\?)[\p{L}\p{M}\p{N}.?-]+$/uD', $suffix)) {
            return $suffix . ' — possible character encoding issue';
        }
        if (preg_match('/[^\p{L}\p{M}\p{N}.*_-]/u', $suffix, $match, PREG_OFFSET_CAPTURE)) {
            [$character, $offset] = $match[0];
            $position = mb_strlen(substr($suffix, 0, $offset), 'UTF-8') + 1;
            $code = \IntlChar::ord($character);

            return sprintf('%s (U+%04X) at position %d of %d', \IntlChar::charName($code) ?: 'Unsupported character', $code, $position, $length);
        }

        return $length > 64 ? sprintf('Long suffix (%d characters)', $length) : $suffix;
    }

    public static function row(string $tld, ?array $existing, array $quote, float $rate, array $rule, int $registrarId): array
    {
        $new = $existing === null;
        $payload = ['tld' => $tld];
        if ((int) ($existing['tld_registrar_id'] ?? 0) !== $registrarId) {
            $payload['tld_registrar_id'] = $registrarId;
        }
        $registration = $quote['registration'] ?? [];
        $prices = [];
        $blocked = !empty($registration['additional_fields_blocked']) ? 'Registrar field definitions unavailable or ambiguous' : null;
        if ($new && $quote['price_years'] !== 1) {
            $blocked ??= 'A one-year quote is required';
        }
        foreach (Pricing::FIELDS as $field) {
            $cost = $quote['prices'][$field] ?? null;
            if ($cost === null) {
                if ($new && $field === 'price_transfer') {
                    // Core requires a numeric price even when transfers are disabled.
                    $payload['price_transfer'] = 0.0;
                    $payload['allow_transfer'] = false;
                } elseif ($new) {
                    $blocked ??= 'Missing a required price';
                }

                continue;
            }
            if ((!is_float($cost) && !is_int($cost)) || !is_finite($cost) || $cost < 0) {
                throw new InformationException('Invalid registrar price.');
            }
            $sale = null;
            if ($new && $quote['price_years'] === 1) {
                $sale = $field === 'price_transfer' && (float) $cost === 0.0
                    ? 0.0 : Pricing::calculate($cost * $rate, ...$rule);
                $payload[$field] = $sale;
            }
            $prices[$field] = ['cost' => $cost, 'sale' => $sale];
        }
        if ($new) {
            $payload['active'] = false;
            $payload['require_transfer_code'] = $registration['require_transfer_code'] ?? false;
            if (!empty($registration['years'])) {
                $payload['periods'] = implode(',', $registration['years']);
                $payload['min_years'] = min($registration['years']);
            }
        }
        $changes = [];
        if (!empty($registration['additional_fields'])) {
            $current = json_decode($existing['additional_fields'] ?? '[]', true, 64, JSON_THROW_ON_ERROR);
            $incoming = $registration['additional_fields'];
            // An unresolved translation must not erase an existing description.
            if (!empty($registration['missing_translations'])) {
                $byKey = array_column($current, null, 'key');
                foreach ($incoming as &$field) {
                    $prior = $byKey[$field['key']] ?? [];
                    if (trim($field['description'] ?? '') === '' && isset($prior['description'])) {
                        $field['description'] = $prior['description'];
                    }
                }
                unset($field);
            }
            $merge = Fields::merge($current, $incoming);
            $changes = $merge['changes'];
            if ($changes) {
                $payload['additional_fields'] = $merge['fields'];
            }
        }

        return [
            'tld' => $tld,
            'new' => $new,
            'active' => (bool) ($existing['active'] ?? false),
            'registrar' => $existing['tld_registrar_id'] ?? null,
            'currency' => $quote['currency'],
            'price_years' => $quote['price_years'],
            'quote_version' => self::quoteVersion($quote),
            'prices' => $prices,
            'restore' => $quote['redemption'] ?? null,
            'changes' => $changes,
            'missing' => $registration['missing_translations'] ?? [],
            'known' => isset($registration['additional_fields']),
            'blocked' => $blocked,
            'payload' => $payload,
            'version' => self::version($existing),
        ];
    }

    public static function quoteVersion(array $quote): string
    {
        $costs = [];
        foreach (Pricing::FIELDS as $field) {
            $costs[$field] = $quote['prices'][$field] ?? null;
        }

        return self::version([$quote['currency'], $quote['price_years'], $costs]);
    }

    public static function version(?array $row): string
    {
        return hash('sha256', serialize($row));
    }

    public static function select(?array $plan, string $id, array $selected): array
    {
        if (!$plan || $plan['expires'] <= time() || !hash_equals($plan['id'], $id) || !$selected || !array_is_list($selected)) {
            throw new InformationException('Select TLDs from a current preview.');
        }
        $rows = [];
        foreach ($selected as $tld) {
            if (!is_string($tld) || isset($rows[$tld]) || !isset($plan['rows'][$tld]) || $plan['rows'][$tld]['blocked'] !== null) {
                throw new InformationException('Invalid selection. Refresh the catalogue.');
            }
            $rows[$tld] = $plan['rows'][$tld];
        }

        return $rows;
    }
}
