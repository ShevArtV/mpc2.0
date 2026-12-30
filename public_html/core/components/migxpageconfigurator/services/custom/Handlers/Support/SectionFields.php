<?php

namespace MpcServices\Handlers\Support;

/**
 * Проверка адреса и значения по схеме секции до записи.
 *
 * ConfigFieldWriter пишет любое имя и превращает обычный текст в пустой список, а
 * отправитель без интерфейса может ошибиться и в имени, и в виде значения. Схема —
 * migxConfig, который создаёт нарезка: по нему же строится форма секции в админке.
 */
class SectionFields
{
    private const SERVICE = [
        'id', 'section_name', 'file_name', 'hide_section', 'copy_from_origin', 'is_static',
        'position', 'lexicon_prefix', 'MIGX_id', 'MIGX_formname',
    ];
    private const SETTINGS_TAB = 0;

    private \modX $modx;
    /** @var array<string,array<int,array>> имя migxConfig => вкладки */
    private array $tabs = [];

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
        // Без этого migxConfig для xPDO не существует, если migx никто не подключил раньше.
        $modx->addPackage('migx', $modx->getOption('core_path') . 'components/migx/model/');
    }

    /**
     * Проверить запись поля; значение возвращается в том виде, в каком его хранит секция.
     *
     * @param mixed $value
     */
    public function field(array $section, array $address, $value): string
    {
        $path = $address['path'] ?? (isset($address['parentField'])
            ? [['field' => $address['parentField'], 'idx' => $address['idx']]] : []);
        [$config, $row] = $this->descend($section, $path);
        $name = $address['fieldName'];
        $field = $this->definition($config, $name, $path === [], $row);

        if ($value === null) {
            throw new WriteRefused('param', ['param' => 'value']);
        }
        if (self::isTable($field)) {
            $this->checkRows((string)($field['configs'] ?? ''), $value, [$row[$name] ?? null], $name);
        } elseif (is_array($value)) {
            throw new WriteRefused('not_text', ['field' => $name]);
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return is_array($value) ? (string)json_encode($value, JSON_UNESCAPED_UNICODE) : (string)$value;
    }

    /** Проверить операцию над строками: поле — таблица, названные строки в ней есть. */
    public function rows(array $section, array $address): void
    {
        $path = $address['path'] ?? [];
        [$config, $row] = $this->descend($section, $path);
        $name = $address['parentField'];
        $this->table($this->definition($config, $name, $path === [], $row), $name);
        $rows = self::decode($row[$name] ?? '') ?? [];
        foreach (['idx', 'fromIdx', 'toIdx'] as $key) {
            if (isset($address[$key])) {
                $this->row($rows, $address[$key], $name);
            }
        }
    }

    /** @return array{0:string,1:array} схема и данные строки, в которой лежит поле */
    private function descend(array $section, array $path): array
    {
        $config = self::config($section);
        $row = $section;
        foreach ($path as $depth => $step) {
            $name = $step['field'];
            $field = $this->definition($config, $name, $depth === 0, $row);
            $this->table($field, $name);
            $row = $this->row(self::decode($row[$name] ?? '') ?? [], $step['idx'], $name);
            $config = (string)($field['configs'] ?? '');
        }
        return [$config, $row];
    }

    /** Имя схемы секции. */
    public static function config(array $section): string
    {
        return (string)(($section['MIGX_formname'] ?? '') ?: ($section['section_name'] ?? ''));
    }

    private function row(array $rows, int $idx, string $table): array
    {
        if (!isset($rows[$idx]) || !is_array($rows[$idx])) {
            throw new WriteRefused('row', ['idx' => $idx, 'field' => $table, 'count' => count($rows)]);
        }
        return $rows[$idx];
    }

    /** Описание поля; служебное и неизвестное — отказ. */
    private function definition(string $config, string $name, bool $top, array $row): array
    {
        $fields = $this->fields($config);
        $service = $top ? $this->serviceFields($config) : ['MIGX_id' => true];
        if (isset($service[$name])) {
            throw new WriteRefused('service_field', ['field' => $name]);
        }
        if (!isset($fields[$name])) {
            throw new WriteRefused('unknown_field', [
                'field' => $name,
                'fields' => implode(', ', array_keys(array_diff_key($fields, $service))),
            ]);
        }
        return $fields[$name];
    }

    public static function isTable(array $field): bool
    {
        return ($field['inputTVtype'] ?? '') === 'migx';
    }

    private function table(array $field, string $name): void
    {
        if (!self::isTable($field)) {
            throw new WriteRefused('not_table', ['field' => $name]);
        }
    }

    /**
     * Значение таблицы — список строк с известными полями. Поля, которые в строках уже
     * есть, допустимы: сайт мог завести их мимо схемы.
     *
     * @param mixed $value
     * @param array $current прежние значения этой таблицы
     */
    private function checkRows(string $config, $value, array $current, string $name): void
    {
        if ($value === '' || $value === []) {
            return;
        }
        $rows = self::decode($value);
        if ($rows === null || $rows !== array_values($rows)) {
            throw new WriteRefused('not_rows', ['field' => $name]);
        }
        $fields = $this->fields($config);
        $known = [];
        foreach ($current as $table) {
            foreach (self::decode($table) ?? [] as $row) {
                foreach (is_array($row) ? $row : [] as $key => $cell) {
                    $known[$key][] = $cell;
                }
            }
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new WriteRefused('not_rows', ['field' => $name]);
            }
            foreach ($row as $key => $cell) {
                if ($key === 'MIGX_id') {
                    continue;
                }
                if (!isset($fields[$key])) {
                    if (isset($known[$key])) {
                        continue;
                    }
                    throw new WriteRefused('unknown_field', [
                        'field' => $name . '.' . $key,
                        'fields' => implode(', ', array_keys($fields)),
                    ]);
                }
                if (self::isTable($fields[$key])) {
                    $this->checkRows((string)($fields[$key]['configs'] ?? ''), $cell, $known[$key] ?? [], $name . '.' . $key);
                } elseif (is_array($cell)) {
                    throw new WriteRefused('not_text', ['field' => $name . '.' . $key]);
                }
            }
        }
    }

    /** @return array<string,array> поля схемы по именам */
    public function fields(string $config): array
    {
        return self::named(array_merge([], ...array_map(
            static fn(array $tab): array => self::decode($tab['fields'] ?? []) ?? [],
            array_values($this->tabs($config))
        )));
    }

    /** @return array<string,mixed> */
    private function serviceFields(string $config): array
    {
        $service = array_fill_keys(self::SERVICE, true);
        $base = (string)$this->modx->getOption('mpc_base_section_name', null, 'mpc_base');
        foreach (array_filter([$this->load($base), $this->load($config)]) as $tabs) {
            $service += self::named(self::decode($tabs[self::SETTINGS_TAB]['fields'] ?? []) ?? []);
        }
        return $service;
    }

    private function tabs(string $config): array
    {
        $tabs = $this->load($config);
        if (!$tabs) {
            throw new WriteRefused('no_schema', ['config' => $config]);
        }
        return $tabs;
    }

    private function load(string $config): array
    {
        if (!isset($this->tabs[$config])) {
            $object = $config === '' ? null : $this->modx->getObject('migxConfig', ['name' => $config]);
            $tabs = $object ? self::decode($object->get('formtabs')) : null;
            $this->tabs[$config] = array_filter($tabs ?? [], 'is_array');
        }
        return $this->tabs[$config];
    }

    private static function named(array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (is_array($field) && (string)($field['field'] ?? '') !== '') {
                $out[(string)$field['field']] = $field;
            }
        }
        return $out;
    }

    /** @param mixed $value */
    public static function decode($value): ?array
    {
        $value = is_string($value) ? json_decode($value, true) : $value;
        return is_array($value) ? $value : null;
    }
}
