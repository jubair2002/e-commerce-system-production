<?php

declare(strict_types=1);

namespace App\Seller;

final class I18n
{
    /** @var array<string, string>|null */
    private static ?array $messages = null;

    public static function load(string $lang = 'en'): void
    {
        $safeLang = preg_replace('/[^a-zA-Z0-9_-]/', '', $lang) ?: 'en';
        $path = __DIR__ . '/lang/' . $safeLang . '.php';
        if (!is_file($path)) {
            $path = __DIR__ . '/lang/en.php';
        }
        $data = require $path;
        self::$messages = is_array($data) ? $data : [];
    }

    /**
     * Translate a message key with optional {placeholder} replacements.
     *
     * @param array<string, string|int|float> $vars
     */
    public static function get(string $key, array $vars = []): string
    {
        if (self::$messages === null) {
            self::load('en');
        }
        $text = self::$messages[$key] ?? $key;
        if ($vars !== []) {
            $replace = [];
            foreach ($vars as $k => $v) {
                $replace['{' . $k . '}'] = (string)$v;
            }
            $text = strtr($text, $replace);
        }
        return $text;
    }
}
