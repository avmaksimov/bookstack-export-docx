<?php
namespace DocxExport;

use Symfony\Component\Process\ExecutableFinder;

final class Registry
{
    public static function locale(): string
    {
        return strtolower(str_replace('_', '-', user()->getLocale()->htmlLang()));
    }

    public static function text(string $key): string
    {
        $locale = self::locale();
        $language = explode('-', $locale)[0];
        foreach (array_unique([$locale, $language, 'en']) as $candidate) {
            if (!preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/D', $candidate)) {
                continue;
            }
            $file = __DIR__ . '/../lang/' . $candidate . '/messages.php';
            if (is_file($file)) {
                $messages = require $file;
                if (isset($messages[$key])) {
                    return $messages[$key];
                }
            }
        }
        return $key;
    }

    public static function binary(): ?string
    {
        return (new ExecutableFinder())->find('pandoc');
    }
}
