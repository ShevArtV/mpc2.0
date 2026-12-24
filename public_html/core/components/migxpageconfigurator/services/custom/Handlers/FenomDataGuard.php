<?php

namespace MpcServices\Handlers;

/**
 * Значения полей ресурса и секций — данные, а не разметка Fenom.
 *
 * Отрендеренная секция сохраняется в файл и проходит через Fenom ещё раз,
 * поэтому подставленное значение не должно стать в нём кодом. До подстановки
 * protect() заменяет значимые для Fenom символы метками (несимволы Unicode
 * для внутреннего употребления: в текстах их не бывает), после сборки finalize() возвращает
 * символы в виде, который Fenom не исполняет.
 *
 * Обычные значения (без разметки Fenom) не меняются вовсе. Ключи словарей
 * `{'ключ' | lexicon}` остаются рабочими. Разметка самих шаблонов не
 * затрагивается: метки получают только значения.
 *
 * PURE, без modX.
 */
class FenomDataGuard
{
    /** Метка => исходный текст. */
    private const MARKS = [
        "\u{FDD0}" => '{',
        "\u{FDD1}" => '##',
        "\u{FDD2}" => '|',
        "\u{FDD3}" => '\\',
        "\u{FDD4}" => '$',
        "\u{FDD5}" => '=>',
        "\u{FDD6}" => '(',
    ];

    /** Вне тегов Fenom: HTML-сущности, которые браузер раскроет обратно. */
    private const HTML = ["\u{FDD0}" => '&#123;', "\u{FDD1}" => '&#35;#'] + self::MARKS;

    /** В script/style сущности не раскрываются; `{` с пробелом Fenom не разбирает. */
    private const RAW = ["\u{FDD0}" => '{ ', "\u{FDD1}" => '# #'] + self::MARKS;

    /** Любая метка, побайтно. */
    private const ANY = '/\xEF\xB7[\x90-\x96]/';

    private const LEXICON_KEY = '/\{\s*\'[\w.\-:\/]+\'\s*\|\s*lexicon\s*\}/u';

    /** @var array<string,true> поля, где Fenom разрешён настройкой */
    private array $allowed = [];

    public function __construct(string $allowedFields = '')
    {
        foreach (explode(',', $allowedFields) as $name) {
            if (($name = trim($name)) !== '') {
                $this->allowed[$name] = true;
            }
        }
    }

    /**
     * Метки во всех строках массива.
     *
     * @param array $data
     * @param string[] $skip ключи верхнего уровня с уже собранной разметкой
     */
    public function protect(array $data, array $skip = []): array
    {
        foreach ($data as $key => $value) {
            if (isset($this->allowed[(string)$key]) || in_array($key, $skip, true)) {
                continue;
            }
            if (is_array($value)) {
                $data[$key] = $this->protect($value);
            } elseif (is_string($value)) {
                $data[$key] = $this->protectValue($value);
            }
        }
        return $data;
    }

    /** Данные для прямого вывода: без меток, сразу в безопасном виде. */
    public function neutralize(array $data): array
    {
        foreach ($data as $key => $value) {
            if (isset($this->allowed[(string)$key])) {
                continue;
            }
            if (is_array($value)) {
                $data[$key] = $this->neutralize($value);
            } elseif (is_string($value)) {
                $data[$key] = self::finalize($this->protectValue($value));
            }
        }
        return $data;
    }

    private function protectValue(string $value): string
    {
        if (strpbrk($value, "{#'\"\$\\") === false && !preg_match(self::ANY, $value)) {
            return $value;
        }
        $value = str_replace(array_keys(self::MARKS), '', $value); // чужих меток в данных быть не может

        // JSON: разметкой могут быть только его строки, структура нужна шаблонам.
        if (($value[0] ?? '') === '{' || ($value[0] ?? '') === '[') {
            json_decode($value);
            if (json_last_error() === JSON_ERROR_NONE) {
                return (string)preg_replace_callback('/"((?:[^"\\\\]|\\\\.)*+)"/s', function ($m) {
                    return '"' . $this->mark($m[1]) . '"';
                }, $value);
            }
        }
        $value = $this->mark($value);

        // Обратная косая в конце съела бы закрывающую кавычку литерала шаблона.
        if (substr($value, -1) === '\\') {
            $tail  = strlen($value) - strlen(rtrim($value, '\\'));
            $value = substr($value, 0, -$tail) . str_repeat("\u{FDD3}", $tail);
        }
        return $value;
    }

    private function mark(string $value): string
    {
        $keep  = [];
        $value = (string)preg_replace_callback(self::LEXICON_KEY, static function ($m) use (&$keep) {
            $token        = "\x02MPCLEX" . count($keep) . "\x03";
            $keep[$token] = $m[0];
            return $token;
        }, $value);
        $value = str_replace('##', "\u{FDD1}", $value);
        $value = (string)preg_replace('/\{(?=\S)/', "\u{FDD0}", $value);
        $value = $this->markOperators($value);

        return $keep ? strtr($value, $keep) : $value;
    }

    /**
     * Шаблон может подставить значение внутрь отложенного тега. Кавычка в
     * значении закрыла бы там строку, а операторы после неё стали бы кодом.
     */
    private function markOperators(string $value): string
    {
        if (strpbrk($value, "'\"\$") === false) {
            return $value;
        }
        $value = str_replace('=>', "\u{FDD5}", $value);
        $value = (string)preg_replace('/\|(?=\s*[A-Za-z_])/', "\u{FDD2}", $value);
        $value = (string)preg_replace('/\$(?=[A-Za-z_{])/', "\u{FDD4}", $value);
        return (string)preg_replace('/(?<=[\w\'"\]])(\s*)\(/', "\$1\u{FDD6}", $value);
    }

    /** Метки → символы, которые Fenom выводит текстом. */
    public static function finalize(string $html): string
    {
        $html = self::decodeEscapedMarks($html);
        if (!preg_match(self::ANY, $html)) {
            return $html;
        }
        $html = self::finalizeTags($html);
        $html = (string)preg_replace_callback('#<(script|style)\b[^>]*+>.*?</\1\s*>#is', static function ($m) {
            return strtr($m[0], self::RAW);
        }, $html) ?: $html;

        return strtr($html, self::HTML);
    }

    /** Шаблон мог пропустить значение через json_encode или urlencode. */
    private static function decodeEscapedMarks(string $html): string
    {
        if (stripos($html, '\ufdd') !== false) {
            // `{`, `#`, `\` остаются JSON-последовательностями: их раскроет разбор JSON.
            $html = str_ireplace(
                ['\ufdd0', '\ufdd1', '\ufdd2', '\ufdd3', '\ufdd4', '\ufdd5', '\ufdd6'],
                ['\u007b', '\u0023#', '|', '\\\\', '$', '=>', '('],
                $html
            );
        }
        if (stripos($html, '%EF%B7%9') !== false) {
            $html = str_ireplace(
                ['%EF%B7%90', '%EF%B7%91', '%EF%B7%92', '%EF%B7%93', '%EF%B7%94', '%EF%B7%95', '%EF%B7%96'],
                ['%7B', '%23%23', '%7C', '%5C', '%24', '%3D%3E', '%28'],
                $html
            );
        }
        return $html;
    }

    /**
     * Метка внутри тега Fenom допустима только в строковом литерале. Вне его
     * значение изменило бы сам тег — такой тег выводится текстом.
     */
    private static function finalizeTags(string $html): string
    {
        $out = '';
        $pos = 0;
        $len = strlen($html);
        while (preg_match('/\{(?=[^\s}])/', $html, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $start = $m[0][1];
            $out  .= substr($html, $pos, $start - $pos);
            $pos   = $start + 1;
            $end   = self::tagEnd($html, $start, $len);
            $tag   = $end === -1 ? null : self::finalizeTag(substr($html, $start, $end - $start + 1));
            if ($tag === null) {
                // Незакрытую скобку без меток впереди оставляем как есть.
                $out .= preg_match(self::ANY, $html, $m, 0, $start) ? "\u{FDD0}" : '{';
                continue;
            }
            $out .= $tag;
            $pos  = $end + 1;
        }
        return $out . substr($html, $pos);
    }

    private static function tagEnd(string $html, int $start, int $len): int
    {
        for ($i = $start + 1; $i < $len; $i++) {
            if ($html[$i] === "'" || $html[$i] === '"') {
                $i = FenomFormatter::skipString($html, $i);
            } elseif ($html[$i] === '}') {
                return $i;
            }
        }
        return -1;
    }

    /** null — метка стоит вне строкового литерала. */
    private static function finalizeTag(string $tag): ?string
    {
        if (!preg_match(self::ANY, $tag)) {
            return $tag;
        }
        $out = '';
        for ($i = 0, $len = strlen($tag); $i < $len; $i++) {
            if ($tag[$i] === "'" || $tag[$i] === '"') {
                $end   = FenomFormatter::skipString($tag, $i);
                $marks = ["\u{FDD3}" => '\\\\'] + self::HTML;
                if ($tag[$i] === '"') {
                    $marks["\u{FDD4}"] = '\\$'; // в двойных кавычках $ — подстановка
                }
                $out .= strtr(substr($tag, $i, $end - $i + 1), $marks);
                $i = $end;
                continue;
            }
            if ($tag[$i] === "\xEF" && preg_match(self::ANY, substr($tag, $i, 3))) {
                return null;
            }
            $out .= $tag[$i];
        }
        return $out;
    }
}
