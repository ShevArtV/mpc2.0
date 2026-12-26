<?php

namespace MpcVEServices\Handlers\Support;

/**
 * Замена ключей словаря их текстами — в поле и внутри строк списка. Ключ, текста которого
 * нет, текстом не считается: записанный обратно как текст, он стёр бы настоящий.
 */
class KeyTexts
{
    /** @var array<string, string> */
    private array $texts = [];

    /** @param array<int, array> $dictionaries от общего к частному: последний важнее */
    public function __construct(array $dictionaries)
    {
        foreach ($dictionaries as $dictionary) {
            foreach ($dictionary as $key => $text) {
                // «Ключ => тот же ключ» оставил откат прежних версий: это не текст.
                if ((string)$text !== (string)$key) {
                    $this->texts[(string)$key] = (string)$text;
                }
            }
        }
    }

    /**
     * @param mixed $value
     * @param string[] $fields имена поля и списка, в котором оно лежит: из них mpc собирает ключ
     * @return mixed значение с текстами; null — текст какого-то ключа не найден
     */
    public function resolve($value, array $fields)
    {
        try {
            return $this->replace($value, array_filter($fields, static fn(string $field): bool => $field !== ''));
        } catch (\OutOfBoundsException $e) {
            return null;
        }
    }

    /**
     * @param mixed $value
     * @param string[] $fields
     * @return mixed
     */
    private function replace($value, array $fields)
    {
        if (is_array($value)) {
            foreach ($value as $name => $item) {
                $value[$name] = $this->replace($item, is_string($name) ? array_merge($fields, [$name]) : $fields);
            }
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return $value;
        }
        if (isset($this->texts[$value])) {
            return $this->texts[$value];
        }
        $rows = $value[0] === '[' || $value[0] === '{' ? json_decode($value, true) : null;
        if (is_array($rows)) {
            $replaced = $this->replace($rows, $fields);
            return $replaced === $rows ? $value : json_encode($replaced, JSON_UNESCAPED_UNICODE);
        }
        if (self::looksLikeKey($value, $fields)) {
            throw new \OutOfBoundsException($value);
        }
        return $value;
    }

    /**
     * Ключ mpc — «<секция>_[<список>_<номер>_]<поле>[_<номер>]», у файла картинки вместо
     * своего поля стоит имя картинки.
     *
     * @param string[] $fields
     */
    private static function looksLikeKey(string $value, array $fields): bool
    {
        foreach ($fields as $field) {
            if (preg_match('/^[\w.-]+_' . preg_quote($field, '/') . '(_\d+)?$/Du', $value) === 1) {
                return true;
            }
        }
        return false;
    }
}
