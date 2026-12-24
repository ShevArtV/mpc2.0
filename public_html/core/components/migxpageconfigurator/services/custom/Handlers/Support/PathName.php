<?php

namespace MpcServices\Handlers\Support;

/**
 * Имя файла из пути. basename() и pathinfo() в PHP 7.4 зависят от локали
 * сервера: в `C` они отбрасывают кириллицу в начале имени.
 */
class PathName
{
    public static function base(string $path, string $suffix = ''): string
    {
        $path = rtrim(str_replace(['\\', "\0"], ['/', ''], trim($path)), '/');
        $pos  = strrpos($path, '/');
        $name = $pos === false ? $path : (string)substr($path, $pos + 1);

        $length = strlen($suffix);
        return $length && strlen($name) > $length && substr($name, -$length) === $suffix
            ? substr($name, 0, -$length)
            : $name;
    }

    /**
     * Код языка (`ru`, `pt-br`, `zh_CN`) или запасное значение. Код становится
     * каталогом словаря, а приходит в том числе из cookie посетителя.
     */
    public static function culture(string $culture, string $fallback = ''): string
    {
        $culture = trim($culture);
        return preg_match('/^[a-z]{2,3}([-_][a-zA-Z]{2,4})?\z/', $culture) ? $culture : $fallback;
    }

    /** @return array{0:string,1:string} имя без расширения и расширение */
    public static function split(string $path): array
    {
        $name = self::base($path);
        $pos  = strrpos($name, '.');
        return $pos === false ? [$name, ''] : [substr($name, 0, $pos), (string)substr($name, $pos + 1)];
    }
}
