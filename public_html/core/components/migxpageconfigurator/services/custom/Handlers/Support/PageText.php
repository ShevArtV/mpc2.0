<?php

namespace MpcServices\Handlers\Support;

use MpcServices\Handlers\Grabber\LexiconKeyHelper;
use MpcServices\Handlers\Grabber\LexiconManager;
use MpcServices\Handlers\LexiconWriter;

/**
 * Значение, присланное процессору, раскладывает на словарь и секцию. Каждое поле, в том
 * числе внутри таблицы и медиазаписи, идёт туда, откуда его читает шаблон: ключ вместо
 * адреса картинки ломает страницу, а текст вместо ключа выводится пустым.
 */
class PageText
{
    private const NOT_TEXT = ['checkbox', 'listbox', 'listbox-multiple', 'number', 'date', 'file', 'resourcelist', 'option'];

    private \modX $modx;
    private SectionFields $fields;
    private LexiconManager $manager;
    private LexiconWriter $writer;
    private string $ident;
    private SectionTemplate $template;
    private array $section = [];
    private PageKeys $keys;
    private string $prefix = '';
    /** @var array<string,true> ключи, которые прислали в самом значении */
    private array $sent = [];

    public function __construct(\modX $modx, LexiconManager $manager, LexiconWriter $writer, string $ident)
    {
        $this->modx = $modx;
        $this->fields = new SectionFields($modx);
        $this->manager = $manager;
        $this->writer = $writer;
        $this->ident = $ident;
    }

    /**
     * @param array $path путь до строки, в которой лежит поле: [{field, idx}]
     * @param mixed $current
     * @param mixed $value
     * @return mixed что положить в секцию
     */
    public function store(string $configJson, array $address, array $path, $current, $value)
    {
        $section = $this->section = self::section($configJson, (string)$address['section']);
        // И присланное: в нём может быть ключ, которого на странице уже нет.
        $this->keys = new PageKeys([SectionFields::decode($configJson), $value]);
        $this->template = new SectionTemplate($this->modx, $section);
        $this->prefix = (string)($section['lexicon_prefix'] ?? '');
        $this->manager->setContext($this->prefix, false);
        $name = (string)$address['fieldName'];
        $schema = $this->fields->fields(SectionFields::config($section));
        $steps = [];
        foreach ($path as $step) {
            $schema = $this->inner($schema[$step['field']] ?? []);
            $steps[] = $step + ['fields' => $schema];
        }
        $this->sent = [];
        $this->collect($value);
        return $this->cell($steps, $schema[$name] ?? [], $name, $current, $value);
    }

    /**
     * @param mixed $current
     * @param mixed $value
     * @return mixed
     */
    private function cell(array $steps, array $field, string $name, $current, $value)
    {
        if (SectionFields::isTable($field)) {
            return $this->table($steps, $field, $name, $current, $value);
        }
        if (!is_string($value) || $value === '' || $this->writer->has($this->ident, $value)) {
            return $value;
        }
        $key = is_string($current) && $current !== '' && !isset($this->sent[$current])
            && $this->writer->has($this->ident, $current) && !$this->manager->isExcluded($current)
            && !PageKeys::shared($this->section, $current)
            ? $current : $this->newKey($steps, $field, $name, $current);
        if ($key === '') {
            return $value;
        }
        if (!$this->writer->set($this->ident, $key, $value)) {
            throw new WriteRefused('storage');
        }
        return $key;
    }

    /**
     * @param mixed $current
     * @param mixed $value
     * @return mixed в том же виде: массивом или строкой JSON
     */
    private function table(array $steps, array $field, string $name, $current, $value)
    {
        $rows = SectionFields::decode($value);
        if (!$rows) {
            return $value;
        }
        $schema = $this->inner($field);
        $before = SectionFields::decode($current) ?? [];
        foreach ($rows as $idx => $row) {
            $inside = array_merge($steps, [['field' => $name, 'idx' => (int)$idx, 'fields' => $schema]]);
            foreach (is_array($row) ? $row : [] as $key => $cell) {
                if ($key !== 'MIGX_id') {
                    $rows[$idx][$key] = $this->cell($inside, $schema[$key] ?? [], (string)$key, $before[$idx][$key] ?? null, $cell);
                }
            }
        }
        return is_array($value) ? $rows : json_encode($rows, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Ключ для поля, у которого его ещё нет; '' — поле выводится без словаря.
     *
     * @param mixed $current
     */
    private function newKey(array $steps, array $field, string $name, $current): string
    {
        $media = MediaText::rule($steps, $name);
        if ($media === false || !$this->isText($media ?? $this->plainRule($steps, $field, $name))) {
            return '';
        }
        $key = $media === null
            ? LexiconKeyHelper::getLexiconKeyForPath($this->prefix, $steps, $name)
            : $this->mediaKey($media, $steps, $name);
        $key = $key === '' ? '' : $this->keys->take($key, $current);
        return $this->manager->isExcluded($key) ? '' : $key;
    }

    /** @return array{type:string,name:string,parent:string} */
    private function plainRule(array $steps, array $field, string $name): array
    {
        $input = strtolower((string)($field['inputTVtype'] ?? ''));
        $shown = $this->template->throughLexicon($name, count($steps));
        $type = strpos($input, 'image') === false ? 'text' : 'image';
        if ($shown === false || ($shown === null && in_array($input, self::NOT_TEXT, true))) {
            $type = '';
        } elseif ($shown === true) {
            $type = 'text';
        }
        return ['type' => $type, 'name' => $name, 'parent' => implode('_', array_column($steps, 'field'))];
    }

    private function isText(array $rule): bool
    {
        return $this->manager->shouldLexiconize($rule['type'], $rule['name'], $rule['parent']);
    }

    /** Ключ, какой дала бы нарезка; у второй и следующих записей поля — по полному пути. */
    private function mediaKey(array $media, array $steps, string $name): string
    {
        $own = array_slice($steps, $media['lead']);
        if ($media['name'] === 'source') {
            $key = LexiconKeyHelper::getLexiconKeyForPath($this->prefix, array_slice($steps, 0, $media['lead']), 'source');
            return $key !== '' && $own[0]['idx'] ? $key . '_' . $own[0]['idx'] : $key;
        }
        return array_filter(array_column($own, 'idx'))
            ? LexiconKeyHelper::getLexiconKeyForPath($this->prefix, $steps, $name)
            : LexiconKeyHelper::getLexiconKeyForPath($this->prefix, array_slice($steps, 0, $media['lead']), $media['name']);
    }

    /** На ключ в поле ссылается и другое поле этой секции. */
    public static function sharesKey(string $configJson, string $section, string $key): bool
    {
        return PageKeys::shared(self::section($configJson, $section), $key);
    }

    private static function section(string $configJson, string $name): array
    {
        foreach (json_decode($configJson, true) ?: [] as $section) {
            if (is_array($section) && in_array($name, [$section['section_name'] ?? null, $section['MIGX_formname'] ?? null], true)) {
                return $section;
            }
        }
        return [];
    }

    /** Поля таблицы; у таблицы без схемы — ни одного. */
    private function inner(array $field): array
    {
        $config = (string)($field['configs'] ?? '');
        return $config === '' ? [] : $this->fields->fields($config);
    }

    /** @param mixed $value */
    private function collect($value): void
    {
        $rows = SectionFields::decode($value);
        if ($rows !== null) {
            array_walk($rows, function ($cell): void { $this->collect($cell); });
        } elseif (is_string($value) && $value !== '' && $this->writer->has($this->ident, $value)) {
            $this->sent[$value] = true;
        }
    }
}
