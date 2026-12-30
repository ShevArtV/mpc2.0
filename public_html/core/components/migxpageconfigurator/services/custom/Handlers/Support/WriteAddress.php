<?php

namespace MpcServices\Handlers\Support;

/**
 * Адрес правки из присланных параметров. Уровень, наследование и вид записи ставит
 * сервер, поэтому запись не может уйти дальше страницы из id.
 */
final class WriteAddress
{
    private const FIXED = ['level' => 'resource', 'inherit' => 'copy', 'isolate' => true];
    private const INDEXES = ['add' => [], 'delete' => ['idx'], 'move' => ['fromIdx', 'toIdx']];

    /** @param mixed $id */
    public static function id($id): int
    {
        $rid = self::integer($id);
        if ($rid === null || $rid === 0) {
            throw new WriteRefused('id');
        }
        return $rid;
    }

    /** @param array $sent section, fieldName, parentField, idx, path */
    public static function field(int $rid, array $sent): array
    {
        $address = ['type' => 'field'] + self::base($rid, $sent);
        $address['fieldName'] = self::name($sent, 'fieldName');
        $hasRow = self::given($sent['idx'] ?? null);
        if (isset($address['path'])) {
            if ($hasRow || self::given($sent['parentField'] ?? null)) {
                throw new WriteRefused('two_addresses');
            }
            return $address;
        }
        if (self::given($sent['parentField'] ?? null) !== $hasRow) {
            throw new WriteRefused('row_address');
        }
        if ($hasRow) {
            $address['parentField'] = self::name($sent, 'parentField');
            $address['idx'] = self::index($sent, 'idx');
        }
        return $address;
    }

    /** @param array $sent section, parentField, op, idx, fromIdx, toIdx, path */
    public static function row(int $rid, array $sent): array
    {
        $op = $sent['op'] ?? null;
        if (!is_string($op) || !isset(self::INDEXES[$op])) {
            throw new WriteRefused('op');
        }
        $address = self::base($rid, $sent) + ['op' => $op, 'parentField' => self::name($sent, 'parentField')];
        foreach (self::INDEXES[$op] as $name) {
            $address[$name] = self::index($sent, $name);
        }
        return $address;
    }

    private static function base(int $rid, array $sent): array
    {
        $address = self::FIXED + ['resourceId' => $rid, 'section' => self::name($sent, 'section')];
        $path = self::path($sent['path'] ?? null);
        return $path ? $address + ['path' => $path] : $address;
    }

    /** @param mixed $path список {field, idx}, можно строкой JSON */
    private static function path($path): array
    {
        if (!self::given($path) || $path === []) {
            return [];
        }
        $steps = is_string($path) ? json_decode($path, true) : $path;
        if (!is_array($steps)) {
            throw new WriteRefused('path');
        }
        $out = [];
        foreach ($steps as $step) {
            $idx = is_array($step) ? self::integer($step['idx'] ?? null) : null;
            if ($idx === null || !is_string($step['field'] ?? null) || $step['field'] === '') {
                throw new WriteRefused('path');
            }
            $out[] = ['field' => $step['field'], 'idx' => $idx];
        }
        return $out;
    }

    private static function name(array $sent, string $key): string
    {
        $value = $sent[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new WriteRefused('param', ['param' => $key]);
        }
        return $value;
    }

    private static function index(array $sent, string $key): int
    {
        $value = self::integer($sent[$key] ?? null);
        if ($value === null) {
            throw new WriteRefused('index', ['param' => $key]);
        }
        return $value;
    }

    /**
     * Приведение (int) превратило бы true и "50abc" в чужой номер.
     *
     * @param mixed $value
     */
    private static function integer($value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        return is_string($value) && preg_match('/^(0|[1-9]\d{0,9})$/D', $value) ? (int)$value : null;
    }

    /** @param mixed $value */
    private static function given($value): bool
    {
        return $value !== null && $value !== '';
    }
}
