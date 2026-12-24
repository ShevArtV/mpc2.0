<?php

namespace MpcServices\Handlers\Support;

/**
 * Тексты отказов из словаря пакета. С MODX — на языке админки, без него (тесты,
 * ранний отказ) — на русском из файла пакета.
 */
final class Texts
{
    /** @var (callable(string, array): mixed)|null */
    private static $translate = null;
    private static ?array $russian = null;

    /** @param object $modx экземпляр modX */
    public static function useModx(object $modx): void
    {
        self::$translate = static function (string $key, array $params) use ($modx) {
            if (empty($modx->lexicon)) {
                return '';
            }
            $modx->lexicon->load('migxpageconfigurator:default');
            return $modx->lexicon($key, $params);
        };
    }

    public static function get(string $key, array $params = []): string
    {
        $text = self::$translate ? (string)(self::$translate)($key, $params) : '';
        if ($text !== '' && $text !== $key) {
            return $text;
        }
        if (self::$russian === null) {
            $_lang = [];
            include dirname(__DIR__, 4) . '/lexicon/ru/default.inc.php';
            self::$russian = $_lang;
        }
        $replace = [];
        foreach ($params as $name => $value) {
            $replace['[[+' . $name . ']]'] = (string)$value;
        }
        return strtr(self::$russian[$key] ?? $key, $replace);
    }
}
