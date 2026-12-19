<?php

$defaultBannedWords = implode(',', [
    'child',
    'children',
    'kid',
    'kids',
    'young',
    'youth',
    'underage',
    'under-aged',
    'minor',
    'minors',
    'loli',
    'shota',
    'preteen',
    'pre-teen',
    'teen',
    'teenager',
    'toddler',
    'infant',
    'baby',
    'newborn',
    'adolescent',
    'pedophile',
    'pedophilia',
    'schoolgirl',
    'schoolboy',
]);

$raw = env('POST_EXPORT_PLATFORM_BANNED_WORDS');
if (!is_string($raw) || trim($raw) === '') {
    $raw = $defaultBannedWords;
}
$words = array_values(array_unique(array_filter(array_map(
    static function (string $part): string {
        return strtolower(trim($part));
    },
    preg_split('/\s*,\s*/', $raw) ?: [],
))));

return [
    'platform_banned_words' => $words,
];