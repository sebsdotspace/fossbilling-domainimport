<?php

declare(strict_types=1);

use Box\Mod\Domainimport\Fields;

require_once dirname(__DIR__) . '/Fields.php';

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    exit(1);
}

const SHA256 = '6f75e1d151e04d566ef75a2feb713fa615ef6e8be69c06e668ab5a95490e6a4b';
if (hash_file('sha256', $argv[1]) !== SHA256) {
    throw new RuntimeException('Expected the reviewed Netim 2.14 archive.');
}
$zip = new ZipArchive();
if ($zip->open($argv[1], ZipArchive::RDONLY) !== true) {
    throw new RuntimeException('Unable to read the Netim archive.');
}
$definitions = json_decode($zip->getFromName('additional_fields/additional_fields.json'), true, 32, JSON_THROW_ON_ERROR);
$translations = [];
// Read only literal strings and references to previously defined translations.
$name = null;
foreach (PhpToken::tokenize($zip->getFromName('additional_fields/en.inc.php')) as $token) {
    if ($token->is([T_OPEN_TAG, T_CLOSE_TAG, T_COMMENT, T_WHITESPACE, '=', '"'])) {
        continue;
    }
    if ($name === null && $token->is(T_VARIABLE)) {
        $name = substr($token->text, 1);
        $text = '';
        continue;
    }
    if ($token->is(';')) {
        $translations[$name] = $text;
        $name = null;
        continue;
    }
    $text .= match ($token->id) {
        T_CONSTANT_ENCAPSED_STRING => stripcslashes(substr($token->text, 1, -1)),
        T_ENCAPSED_AND_WHITESPACE => stripcslashes($token->text),
        T_VARIABLE => $translations[substr($token->text, 1)] ?? '{{' . substr($token->text, 1) . '}}',
        default => throw new RuntimeException('Unsupported translation syntax.'),
    };
}
foreach ($translations as &$translation) {
    $translation = trim(html_entity_decode(strip_tags(preg_replace('~<(?:br|/li|/p)\b[^>]*>~i', "\n", $translation)), ENT_QUOTES | ENT_HTML5));
}
unset($translation);
$rows = [];
foreach ($definitions as $suffix => $fields) {
    $suffix = '.' . idn_to_ascii(ltrim($suffix, '.'));
    try {
        $rows[$suffix] = Fields::convert($fields, $translations);
    } catch (InvalidArgumentException $e) {
        $rows[$suffix] = ['error' => $e->getMessage()];
        echo $suffix . ' blocked: ' . $e->getMessage() . PHP_EOL;
        continue;
    }
    foreach ($rows[$suffix]['fields'] as &$field) {
        if (str_contains($field['description'], '{{')) {
            $rows[$suffix]['missing'][] = $field['key'] . ' description';
            unset($field['description']);
        }
    }
    unset($field);
    if ($rows[$suffix]['missing']) {
        echo $suffix . ' requires review: ' . implode(', ', $rows[$suffix]['missing']) . PHP_EOL;
    }
}
$json = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
if (file_put_contents(dirname(__DIR__) . '/netim-fields.json', $json, LOCK_EX) !== strlen($json)) {
    throw new RuntimeException('Could not write the complete catalogue.');
}
echo count($rows) . " suffixes prepared.\n";
