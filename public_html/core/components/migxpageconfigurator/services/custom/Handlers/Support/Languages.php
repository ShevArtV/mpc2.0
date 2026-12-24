<?php

namespace MpcServices\Handlers\Support;

/** Языки словаря: код языка становится каталогом, поэтому всё, что на код не похоже, отбрасывается. */
final class Languages
{
    /** Язык оригиналов из настройки; недопустимое значение — `ru`. */
    public static function byDefault(string $setting): string
    {
        return PathName::culture($setting, 'ru');
    }

    /**
     * Языки из запроса через запятую, без запроса — каталоги словаря. Язык по умолчанию первый.
     *
     * @return string[]
     */
    public static function select(string $requested, string $lexiconBase, string $default): array
    {
        $names = trim($requested) !== ''
            ? explode(',', $requested)
            : array_map([PathName::class, 'base'], glob($lexiconBase . '*', GLOB_ONLYDIR) ?: []);
        $languages = array_unique(array_filter(array_map([PathName::class, 'culture'], $names)));
        usort($languages, static function (string $a, string $b) use ($default): int {
            return [$a !== $default, $a] <=> [$b !== $default, $b];
        });
        return $languages;
    }
}
