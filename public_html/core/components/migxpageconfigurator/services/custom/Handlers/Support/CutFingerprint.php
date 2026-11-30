<?php

namespace MpcServices\Handlers\Support;

/**
 * Отпечаток входных данных нарезки при сохранении ресурса (чистая логика, без MODX).
 *
 * `OnDocFormSave` на каждое сохранение гонит Grabber+Cutter+Render, хотя при правке
 * `menutitle` ни одно из того, от чего они зависят, не менялось. Отпечаток — sha1
 * канонизированного набора входов; совпал с сохранённым после прошлого прогона —
 * нарезку можно пропустить. Какие именно входы собирать — решает `CutSkipGuard`,
 * здесь только каноникализация, хранение рядом с parsed и разбор HTML.
 */
final class CutFingerprint
{
    /** Версия схемы набора входов: смена — все старые отпечатки перестают совпадать. */
    public const SCHEMA = 1;

    public const EXTENSION = '.mpcfp';

    /** sha1 канонизированного набора: порядок ключей на результат не влияет. */
    public static function compute(array $inputs): string
    {
        return sha1(json_encode(self::canonicalize($inputs), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Рекурсивная сортировка ассоциативных массивов; списки сохраняют порядок. */
    public static function canonicalize($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        $isList = array_keys($value) === range(0, count($value) - 1);
        $out = array_map([self::class, 'canonicalize'], $value);
        if (!$isList) {
            ksort($out, SORT_STRING);
        }
        return $out;
    }

    /** Совпадение: пустой (не сохранённый) отпечаток не совпадает ни с чем. */
    public static function matches(string $stored, string $current): bool
    {
        return $stored !== '' && $current !== '' && hash_equals($stored, $current);
    }

    public static function path(string $parsedDir, int $rid): string
    {
        return $parsedDir . $rid . self::EXTENSION;
    }

    public static function read(string $path): string
    {
        $raw = is_file($path) ? @file_get_contents($path) : false;
        return $raw === false ? '' : trim($raw);
    }

    /**
     * Запись отпечатка. Каталог parsed НЕ создаём: его заводит Render. Нет каталога —
     * отпечатка нет, следующее сохранение пройдёт как раньше.
     */
    public static function write(string $parsedDir, int $rid, string $fingerprint): bool
    {
        if ($fingerprint === '' || !is_dir($parsedDir)) {
            return false;
        }
        return @file_put_contents(self::path($parsedDir, $rid), $fingerprint) !== false;
    }

    /** Имена секций из data-mpc-section (без DOM: нужны только имена файлов). */
    public static function sectionNames(string $html): array
    {
        $names = [];
        if (preg_match_all('/\bdata-mpc-section\s*=\s*(["\'])(.*?)\1/s', $html, $m)) {
            foreach ($m[2] as $name) {
                $name = trim($name);
                if ($name !== '' && strpos($name, '..') === false) {
                    $names[$name] = true;
                }
            }
        }
        return array_keys($names);
    }

    /** Имена TV из data-mpc-tv: TV создаёт и синкает Grabber. */
    public static function tvNames(string $html): array
    {
        $names = [];
        if (preg_match_all('/\bdata-mpc-tv\s*=\s*(["\'])(.*?)\1/s', $html, $m)) {
            foreach ($m[2] as $name) {
                if (($name = trim($name)) !== '') {
                    $names[$name] = true;
                }
            }
        }
        return array_keys($names);
    }

    /** Есть ли заголовок шаблона `<!--##{"templatename":…}##-->`. Нет — не пропускаем. */
    public static function hasTemplateHeader(string $html): bool
    {
        if (!preg_match('/<!--##(.*?)##-->/', $html, $m)) {
            return false;
        }
        $data = json_decode($m[1], true);
        return is_array($data) && !empty($data['templatename']);
    }

    /** sha1 файла по путям; нет файла — пустая строка (отличается от любого хеша). */
    public static function fileHashes(array $paths): array
    {
        $out = [];
        foreach ($paths as $path) {
            $out[$path] = is_file($path) ? (string)@sha1_file($path) : '';
        }
        return $out;
    }
}
