<?php

declare(strict_types=1);

namespace Box\Mod\Domainimport;

use Box\Mod\Servicedomain\TldFieldDefinitions;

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
}
