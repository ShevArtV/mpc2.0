<?php

namespace MpcTests\Stubs;

/** Строка таблицы с интерфейсом xPDOObject. */
class ResolverRow
{
    private \PDO $db;
    private string $table;
    private array $row;
    /** @var string[] */
    private array $columns;

    public function __construct(\PDO $db, string $table, array $row, array $columns)
    {
        [$this->db, $this->table, $this->row, $this->columns] = [$db, $table, $row, $columns];
    }

    public function get(string $field)
    {
        return $this->row[$field] ?? null;
    }

    public function set(string $field, $value): void
    {
        $this->row[$field] = $value;
    }

    public function fromArray(array $row, ...$args): void
    {
        $this->row = $row + $this->row;
    }

    public function save(): bool
    {
        $row = array_intersect_key($this->row, array_flip($this->columns));
        if (isset($this->row['id'])) {
            $sql = "UPDATE {$this->table} SET " . implode(' = ?, ', array_keys($row)) . ' = ? WHERE id = ' . (int)$this->row['id'];
        } else {
            $sql = "INSERT INTO {$this->table} (" . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')';
        }
        $this->db->prepare($sql)->execute(array_map(static function ($value) {
            return is_bool($value) ? (int)$value : $value;
        }, array_values($row)));
        $this->row['id'] = $this->row['id'] ?? (int)$this->db->lastInsertId();
        return true;
    }

    public function remove(): bool
    {
        $this->db->exec("DELETE FROM {$this->table} WHERE id = " . (int)$this->row['id']);
        return true;
    }
}
