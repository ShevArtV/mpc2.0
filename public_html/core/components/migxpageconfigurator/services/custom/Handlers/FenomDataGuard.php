<?php

namespace MpcServices\Handlers;

/**
 * Значения полей ресурса и секций — данные, а не разметка Fenom.
 *
 * Отрендеренная секция сохраняется в файл и проходит через Fenom ещё раз,
 * поэтому подставленное значение не должно стать в нём кодом. До подстановки
 * protect() отмечает значимые для Fenom символы метками (несимволы Unicode
 * для внутреннего употребления: в текстах их не бывает), после сборки finalize() возвращает
 * символы в виде, который Fenom не исполняет.
 *
 * Обычные значения (без разметки Fenom) не меняются вовсе. Ключи словарей
 * `{'ключ' | lexicon}` остаются рабочими. Разметка самих шаблонов не
 * затрагивается: метки получают только значения. До вывода метка видна
 * шаблону: точное сравнение `==` со строкой, где есть `| $ # { =>` или вызов
 * `имя(`, не сработает — такое поле вносят в `mpc_fenom_allowed_fields`.
 *
 * PURE, без modX.
 */
class FenomDataGuard
{
    /** Скобка значения: стоит вместо `{`, при выводе решаем, безопасна ли она. */
    private const OPEN = "\u{FDD0}";

    /**
     * Спутник: стоит рядом с символом, значимым для Fenom, сам символ остаётся.
     * Поэтому split, replace и другие модификаторы шаблона видят исходный текст.
     */
    private const MARK = "\u{FDD1}";

    /** Любая метка, побайтно (включая метки прежних версий). */
    private const ANY = '/\xEF\xB7[\x90-\x96]/';

    private const LEXICON_KEY = '/\{\s*\'[\w.\-:\/]+\'\s*\|\s*lexicon\s*\}/u';

    /** Спутник ставится перед пробелами оператора и перед именем вызова: ` | `, ` => `, `имя(`. */
    private const OPERATORS = '/[ \t\r\n]{0,8}+(?:\|++|\$|=>|(?<![\w\\\\])(?!\d++\()[\w\\\\]++\()|\A[(>]|=\z/';

    /** Те же символы, записанные в JSON последовательностями: `{ # $ ( = > |` и обратная косая. */
    private const JSON_ESCAPES = '/(?<!\\\\)((?:\\\\\\\\)*+)\\\\u00(7b|23|24|28|3d|3e|7c|5c)/i';

    /** Сколько первых проходов (шаблон секции, обёртка) сейчас выполняется: их результат разбирается ещё раз. */
    private static int $passes = 0;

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
                $data[$key] = $this->protectKeys($this->protect($value));
            } elseif (is_string($value)) {
                $data[$key] = $this->protectValue($value);
            }
        }
        return $data;
    }

    /** Первый проход шаблона: внутри него защищается и то, что шаблон раскодировал сам. */
    public static function firstPass(callable $render)
    {
        self::$passes++;
        try {
            return $render();
        } finally {
            self::$passes--;
        }
    }

    /**
     * Результат модификатора, который меняет запись значения (раскодирует, достаёт из словаря):
     * защита исходного значения на него не распространяется. Вне первого прохода не меняется.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function decoded($value)
    {
        if (self::$passes === 0 || (!is_string($value) && !is_array($value))) {
            return $value;
        }
        $guard = new self();
        return is_array($value) ? $guard->protectKeys($guard->protect($value)) : $guard->protectValue($value);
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

    /** Ключи вложенных массивов тоже приходят из данных: шаблон может вывести их в цикле. */
    private function protectKeys(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $out[is_string($key) ? $this->protectValue($key) : $key] = $value;
        }
        return $out;
    }

    private function protectValue(string $value): string
    {
        if (strpbrk($value, '{#$\\|(=>') === false && !preg_match(self::ANY, $value)) {
            return $value;
        }
        // Раскодированное шаблоном значение уже размечено: скобка возвращается, спутники ставятся заново.
        $value = (string)preg_replace(self::ANY, '', str_replace(self::OPEN, '{', $value));

        // JSON: разметкой могут быть только его строки, структура нужна шаблонам.
        if (($value[0] ?? '') === '{' || ($value[0] ?? '') === '[') {
            json_decode($value);
            if (json_last_error() === JSON_ERROR_NONE) {
                return (string)preg_replace_callback('/"((?:[^"\\\\]|\\\\.)*+)"/s', function ($m) {
                    return '"' . $this->mark($this->decodeJsonEscapes($m[1])) . '"';
                }, $value);
            }
        }
        return $this->mark($value);
    }

    /** Разбор JSON в шаблоне вернул бы `\u007b` скобкой уже после расстановки меток. */
    private function decodeJsonEscapes(string $body): string
    {
        return (string)preg_replace_callback(self::JSON_ESCAPES, static function ($m) {
            $char = chr((int)hexdec($m[2]));
            return $m[1] . ($char === '\\' ? '\\\\' : $char);
        }, $body);
    }

    private function mark(string $value): string
    {
        if (preg_match('/\A#[0-9a-fA-F]{3,8}\z/', $value)) {
            return $value; // цвет: шаблоны сравнивают его со строкой
        }
        $keep  = [];
        $value = preg_replace_callback(self::LEXICON_KEY, static function ($m) use (&$keep) {
            $token        = "\x02MPCLEX" . count($keep) . "\x03";
            $keep[$token] = $m[0];
            return $token;
        }, $value) ?? $value; // null — не UTF-8: ключа лексикона там нет, значение не теряем
        $value = (string)preg_replace(self::OPERATORS, self::MARK . '$0', $value);
        $value = str_replace(['{', '#'], [self::OPEN, self::MARK . '#'], $value);

        // Обратная косая в конце съела бы закрывающую кавычку литерала шаблона,
        // а `#` сложилась бы в `##` с решёткой самого шаблона.
        if (in_array(substr($value, -1), ['\\', '#'], true)) {
            $value .= self::MARK;
        }
        return $keep ? strtr($value, $keep) : $value;
    }

    /**
     * Метки → символы, которые Fenom выводит текстом.
     *
     * Вызывается, когда разметка собрана и отложенные теги `##` уже стали `{`:
     * только тогда видно, попало ли значение внутрь тега.
     */
    public static function finalize(string $html): string
    {
        $html = self::decodeEscapedMarks($html);
        if (!preg_match(self::ANY, $html)) {
            return strpos($html, '*/') === false ? $html : self::finalizeTags($html);
        }
        // `#` на краю куска сложилась бы в `##` с соседним куском.
        $html = (string)preg_replace(
            ['/\A' . self::MARK . '++#/', '/' . self::MARK . '#(?:' . self::MARK . ')*+\z/'],
            self::MARK . '&#35;',
            $html
        );
        $html = self::finalizeTags($html);
        $html = preg_replace_callback('#<(script|style)\b[^>]*+>.*?</\1\s*>#is', static function ($m) {
            return self::restore($m[0], '{ ', '# ');
        }, $html) ?? $html;

        return self::restore($html);
    }

    /**
     * Снимает метки. По умолчанию опасные символы становятся HTML-сущностями,
     * их раскроет браузер; в script/style сущности не раскрываются, там
     * достаточно пробела: `{` с пробелом Fenom не разбирает.
     */
    private static function restore(string $text, string $brace = '&#123;', string $hash = '&#35;'): string
    {
        if (!preg_match(self::ANY, $text)) {
            return $text;
        }
        $marks = '(?:' . self::MARK . ')*+';
        $text  = (string)preg_replace_callback(
            '/' . $marks . '#(?:' . self::MARK . '|#)*+/',
            static function ($m) use ($hash) {
                $count = substr_count($m[0], '#');
                return $count > 1 && strpos($m[0], self::MARK) !== false
                    ? str_repeat($hash, $count - 1) . '#'
                    : $m[0];
            },
            $text
        );
        // `{ ` и `{}` Fenom тегами не считает: CSS и код в значениях остаются как были.
        $text = (string)preg_replace(
            '/' . self::OPEN . '(?=' . $marks . '(?:\}|[ \t\r\n]++(?!\z)))/',
            '{',
            $text
        );
        return (string)preg_replace(self::ANY, '', str_replace(self::OPEN, $brace, $text));
    }

    /** Шаблон мог пропустить значение через json_encode или urlencode. */
    private static function decodeEscapedMarks(string $html): string
    {
        if (stripos($html, '\ufdd') !== false) {
            // `{`, `#` и `$` остаются JSON-последовательностями: их раскроет разбор JSON.
            $html = (string)preg_replace_callback(
                '/(?<!\\\\)((?:\\\\\\\\)*+)\\\\ufdd([01])([ \t]*+)([#\$]?)/i',
                static function ($m) {
                    return $m[1] . ($m[2] === '0' ? '\u007b' : '') . self::MARK . $m[3]
                        . strtr($m[4], ['#' => '\u0023', '$' => '\u0024']);
                },
                $html
            );
        }
        if (stripos($html, '%EF%B7%9') !== false) {
            $html = str_ireplace(['%EF%B7%90', '%EF%B7%91'], ['%7B', ''], $html);
        }
        return $html;
    }

    /**
     * Метка внутри тега Fenom допустима только в строковом литерале. Вне его
     * значение изменило бы сам тег — такой тег выводится текстом.
     */
    private static function finalizeTags(string $html): string
    {
        $out    = '';
        $pos    = 0;
        $len    = strlen($html);
        $ignore = false;
        // Начало тега — как у самого Fenom: любая `{`, кроме `{}` и `{` с пробелом.
        while (preg_match('/\{(?=[^ \t\r\n}])/', $html, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $start = $m[0][1];
            $out  .= substr($html, $pos, $start - $pos);
            $pos   = $start + 1;
            if ($html[$pos] === '*' && ($end = strpos($html, '*}', $pos)) !== false) {
                $out .= substr($html, $start, $end + 2 - $start); // комментарий: кавычки в нём ничего не значат
                $pos  = $end + 2;
                continue;
            }
            $end = self::tagEnd($html, $start, $len);
            $tag = $end === -1 ? null : substr($html, $start, $end - $start + 1);
            if ($tag !== null) {
                $ignore = $ignore ? $tag !== '{/ignore}' : (bool)preg_match('/\A\{ignore\b/', $tag);
                $tag    = self::finalizeTag($tag, $ignore);
            }
            if ($tag === null) {
                // Незакрытую скобку без меток впереди оставляем как есть.
                $out .= preg_match(self::ANY, $html, $m, 0, $start) ? self::OPEN : '{';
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

    /**
     * null — метка стоит вне строкового литерала.
     *
     * Fenom переносит исходный текст тега в комментарий скомпилированного файла,
     * поэтому звёздочка с косой чертой в теге недопустима: в литерале заменяем сущностью, иначе
     * выводим тег текстом. Внутри {ignore} тегов нет, там текст не трогаем.
     */
    private static function finalizeTag(string $tag, bool $ignore = false): ?string
    {
        if (!preg_match(self::ANY, $tag) && ($ignore || strpos($tag, '*/') === false)) {
            return $tag;
        }
        $out = '';
        for ($i = 0, $len = strlen($tag); $i < $len; $i++) {
            if ($tag[$i] === "'" || $tag[$i] === '"') {
                $end  = FenomFormatter::skipString($tag, $i);
                $lit  = self::finalizeLiteral(substr($tag, $i, $end - $i + 1));
                $out .= $ignore ? $lit : str_replace('*/', '*&#47;', $lit);
                $i = $end;
                continue;
            }
            if ($tag[$i] === "\xEF" && preg_match(self::ANY, substr($tag, $i, 3))) {
                return null;
            }
            $out .= $tag[$i];
        }
        return !$ignore && strpos($out, '*/') !== false ? null : $out;
    }

    /** Литерал тега: косая и (в двойных кавычках) `$` значения остаются символами. */
    private static function finalizeLiteral(string $literal): string
    {
        $literal = (string)preg_replace_callback('/\\\\++(?=' . self::MARK . ')/', static function ($m) {
            return $m[0] . $m[0];
        }, $literal);
        if ($literal[0] === '"') {
            $literal = (string)preg_replace('/' . self::MARK . '([ \t\r\n]*+)\$/', self::MARK . '$1\\\\$', $literal);
        }
        return self::restore($literal);
    }
}
