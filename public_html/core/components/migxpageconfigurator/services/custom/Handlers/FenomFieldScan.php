<?php

namespace MpcServices\Handlers;

/**
 * Поиск полей, в значениях которых записан Fenom.
 *
 * Такие значения выводятся текстом, пока имени поля нет в `mpc_fenom_allowed_fields`
 * (см. FenomDataGuard). Класс только читает базу и не зависит от других классов
 * пакета: его подключает установщик, когда в памяти PHP ещё прежние версии классов.
 */
class FenomFieldScan
{
    private const RESOURCE_FIELDS = ['pagetitle', 'longtitle', 'menutitle', 'description', 'introtext', 'content'];

    private const LEXICON_KEY = '/\{\s*\'[\w.\-:\/]+\'\s*\|\s*lexicon\s*\}/u';

    /** Тег Fenom (`{ ` и `{слово:` — это CSS и текст), отложенный тег `##` или переменная шаблона без скобок. */
    private const MARKUP = '/\{(?:[$\'"(\/]|[a-z_]\w*+(?!\s*+[:;,]))|##\s*+[$\'"(!a-z\/]|\$_modx\b|\$resource\b/i';

    /** @var array<string,true> */
    private array $allowed = [];

    /** @var array<string,array{count:int,where:array<string,true>,sample:string}> */
    private array $found = [];

    public function __construct(string $allowedFields = '')
    {
        foreach (explode(',', $allowedFields) as $name) {
            if (($name = trim($name)) !== '') {
                $this->allowed[$name] = true;
            }
        }
    }

    public static function hasFenom(string $value): bool
    {
        return (bool)preg_match(self::MARKUP, preg_replace(self::LEXICON_KEY, '', $value) ?? $value);
    }

    /**
     * @param mixed $value значение поля; JSON внутри строки разбирается
     */
    public function add(string $field, $value, string $where): void
    {
        if (isset($this->allowed[$field])) {
            return;
        }
        if (is_string($value) && in_array($value[0] ?? '', ['[', '{'], true)) {
            $decoded = json_decode($value, true);
            $value   = is_array($decoded) ? $decoded : $value;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $this->add(is_int($key) ? $field : $key, $item, $where);
            }
            return;
        }
        if (!is_string($value) || !self::hasFenom($value)) {
            return;
        }
        $row = $this->found[$field] ?? ['count' => 0, 'where' => [], 'sample' => ''];
        $row['count']++;
        $row['where'][$where] = true;
        $row['sample'] = $row['sample'] !== '' ? $row['sample'] : self::sample($value);
        $this->found[$field] = $row;
    }

    /** @return array<string,array{count:int,where:string[],sample:string}> поля по алфавиту */
    public function result(): array
    {
        $out = $this->found;
        ksort($out);
        return array_map(static function (array $row): array {
            return ['where' => array_keys($row['where'])] + $row;
        }, $out);
    }

    /**
     * Все значения сайта: TV (в них же секции), значения TV по умолчанию и поля ресурсов.
     *
     * @param \xPDO $modx
     * @return array<string,array{count:int,where:string[],sample:string}>
     */
    public function scan($modx): array
    {
        $prefix = (string)$modx->getOption('table_prefix', null, '');
        $has    = static function (string $column): string {
            return "({$column} LIKE '%{%' OR {$column} LIKE '%\$%' OR {$column} LIKE '%##%')";
        };

        foreach ($this->rows($modx, "SELECT v.contentid, t.name, v.value FROM `{$prefix}site_tmplvar_contentvalues` v
            JOIN `{$prefix}site_tmplvars` t ON t.id = v.tmplvarid
            JOIN `{$prefix}site_content` r ON r.id = v.contentid AND r.deleted = 0
            WHERE " . $has('v.value')) as $row) {
            $this->add($row['name'], $row['value'], 'ресурс ' . $row['contentid']);
        }
        foreach ($this->rows($modx, "SELECT name, default_text FROM `{$prefix}site_tmplvars` WHERE " . $has('default_text')) as $row) {
            $this->add($row['name'], $row['default_text'], 'TV ' . $row['name'] . ' (по умолчанию)');
        }
        $fields = self::RESOURCE_FIELDS;
        foreach ($this->rows($modx, 'SELECT id, ' . implode(', ', $fields) . " FROM `{$prefix}site_content`
            WHERE deleted = 0 AND (" . implode(' OR ', array_map($has, $fields)) . ')') as $row) {
            foreach ($fields as $field) {
                $this->add($field, $row[$field], 'ресурс ' . $row['id']);
            }
        }
        return $this->result();
    }

    /** @param \xPDO $modx */
    private function rows($modx, string $sql): iterable
    {
        $stmt = $modx->query($sql);
        if (!$stmt) {
            throw new \RuntimeException('Не удалось прочитать поля сайта: ' . implode(' ', (array)$modx->errorInfo()));
        }
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            yield $row;
        }
    }

    private static function sample(string $value): string
    {
        $value = (string)preg_replace('/\s+/', ' ', $value);
        $value = trim($value);
        return preg_match('/\A.{0,80}/su', $value, $m) ? $m[0] : substr($value, 0, 80);
    }
}
