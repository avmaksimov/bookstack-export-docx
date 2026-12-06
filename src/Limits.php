<?php
namespace DocxExport;

final class Limits
{
    public const DEFAULT_TIMEOUT = 45;
    public const DEFAULT_HEAP_MIB = 512;

    public static function timeout(): int
    {
        return self::bounded(env('DOCX_EXPORT_TIMEOUT', self::DEFAULT_TIMEOUT), self::DEFAULT_TIMEOUT, 15, 600);
    }

    public static function heapMiB(): int
    {
        return self::bounded(env('DOCX_EXPORT_HEAP_MIB', self::DEFAULT_HEAP_MIB), self::DEFAULT_HEAP_MIB, 128, 4096);
    }

    public static function bounded(mixed $value, int $default, int $min, int $max): int
    {
        if (!is_int($value) && (!is_string($value) || !preg_match('/^[0-9]{1,5}$/D', $value))) {
            return $default;
        }
        $number = (int) $value;
        return $number >= $min && $number <= $max ? $number : $default;
    }
}
