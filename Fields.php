<?php

declare(strict_types=1);

namespace Box\Mod\Domainimport;

use Box\Mod\Servicedomain\TldFieldDefinitions;
use InvalidArgumentException;

final class Fields
{
    public static function merge(array $current, array $incoming): array
    {
        $fields = array_column(TldFieldDefinitions::normalize($current), null, 'key');
        $changes = [];
        foreach (TldFieldDefinitions::normalize($incoming) as $field) {
            $key = $field['key'];
            if (($fields[$key] ?? null) !== $field) {
                $changes[$key] = isset($fields[$key]) ? 'updated' : 'added';
                $fields[$key] = $field;
            }
        }

        return ['fields' => TldFieldDefinitions::normalize(array_values($fields)), 'changes' => $changes];
    }

    public static function convert(array $definitions, array $translations): array
    {
        $keys = [];
        $ids = [];
        foreach ($definitions as $index => $definition) {
            $key = $definition['Key'];
            if (str_ends_with($key, '|DOM')) {
                $key = 'netim-domain-' . substr($key, 0, -4);
            } elseif (str_starts_with($key, 'netim-domain-')) {
                throw new InvalidArgumentException('Reserved Netim field prefix.');
            }
            if (in_array($key, $keys, true)) {
                throw new InvalidArgumentException('Duplicate Netim field identifier.');
            }
            $keys[$index] = $key;
            $ids[$definition['Id']][] = $key;
        }

        $missing = [];
        $translate = static function (string $text, string $fallback) use ($translations, &$missing): string {
            return preg_replace_callback('/{{(\w+)}}/', static function (array $match) use ($translations, &$missing, $fallback): string {
                if (!isset($translations[$match[1]])) {
                    $missing[] = $match[1];

                    return $fallback;
                }

                return $translations[$match[1]];
            }, $text);
        };

        $fields = [];
        foreach ($definitions as $index => $definition) {
            $key = $keys[$index];
            $field = [
                'key' => $key,
                'label' => $translate($definition['Name'], $key),
                'type' => $definition['Type'] === 'dropdown' ? 'select' : $definition['Type'],
                'required' => $definition['Options']['Required'] ?? false,
                'description' => $translate($definition['Description'] ?? '', ''),
            ];
            foreach (['Syntax' => 'syntax', 'Regex' => 'pattern'] as $source => $target) {
                if (isset($definition[$source])) {
                    $field[$target] = $definition[$source];
                }
            }
            foreach ($definition['Items'] ?? [] as $item) {
                $field['options'][] = [
                    'value' => $item['Value'],
                    'label' => $translate($item['Description'], $item['Value']),
                    'requires' => array_map(static fn ($id) => count($ids[$id] ?? []) === 1 ? $ids[$id][0] : throw new InvalidArgumentException('Unknown or ambiguous Netim field reference.'), $item['Requires'] ?? []),
                ];
            }
            $fields[] = $field;
        }

        return ['fields' => $fields, 'missing' => array_values(array_unique($missing))];
    }
}
