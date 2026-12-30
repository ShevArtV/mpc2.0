<?php

namespace MpcServices\Handlers\Support;

/**
 * Ключи словаря, на которые уже ссылается страница. После удаления и переноса строк номер
 * строки и её ключ расходятся, поэтому ключ, построенный по номеру, может быть чужим.
 */
class PageKeys
{
    /** @var array<string,int> строка из mpc_config → сколько полей страницы её держат */
    private array $used = [];

    /** @param array $config секции страницы или их часть */
    public function __construct(array $config)
    {
        $this->count($config);
    }

    /**
     * Свободный ключ на основе $key; сразу считается занятым.
     *
     * @param mixed $current что лежит в поле сейчас: свой ключ занятым не считается
     */
    public function take(string $key, $current): string
    {
        while (($this->used[$key] ?? 0) > ($key === $current ? 1 : 0)) {
            $key .= '_1';
        }
        $this->count($key);
        return $key;
    }

    /** На ключ ссылаются два поля секции: запись в одно поменяла бы и другое. */
    public static function shared(array $section, string $key): bool
    {
        return ((new self($section))->used[$key] ?? 0) > 1;
    }

    /** @param mixed $value */
    private function count($value): void
    {
        $rows = SectionFields::decode($value);
        if ($rows !== null) {
            foreach ($rows as $cell) {
                $this->count($cell);
            }
        } elseif (is_string($value) && $value !== '') {
            $this->used[$value] = ($this->used[$value] ?? 0) + 1;
        }
    }
}
