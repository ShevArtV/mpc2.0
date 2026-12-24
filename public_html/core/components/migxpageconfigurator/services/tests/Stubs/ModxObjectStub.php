<?php

namespace MpcTests\Stubs;

/**
 * Заглушка MODX ORM-объекта (modResource, modSystemSetting и т.д.)
 */
class ModxObjectStub extends \modResource
{
    private string $class;
    private array $data = [];

    public function __construct(string $class, array $data = [])
    {
        $this->class = $class;
        $this->data = $data;
    }

    public function get(string $field)
    {
        return $this->data[$field] ?? null;
    }

    public function set(string $field, $value): void
    {
        $this->data[$field] = $value;
    }

    public function save(): bool
    {
        return true;
    }

    public function getTVValue(string $tvName)
    {
        return $this->data["tv_{$tvName}"] ?? '';
    }

    public function setTVValue(string $tvName, $value): bool
    {
        $this->data["tv_{$tvName}"] = $value;
        return true;
    }

    public function toArray(): array
    {
        return $this->data;
    }
}

/**
 * Заглушка MODX Query (xPDOQuery)
 */
class ModxQueryStub
{
    public object $stmt;

    public function __construct()
    {
        $this->stmt = new class {
            public function execute(): bool { return false; }
            public function fetchColumn() { return null; }
        };
    }

    public function leftJoin(string $class, string $alias, string $on): void {}
    public function where(array $conditions): void {}
    public function select(string $fields): void {}
    public function prepare(): void {}
    public function limit(int $limit): void {}
    public function sortby(string $field, string $dir = 'ASC'): void {}
}
