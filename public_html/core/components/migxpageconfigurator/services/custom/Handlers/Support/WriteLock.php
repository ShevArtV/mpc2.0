<?php

namespace MpcServices\Handlers\Support;

/**
 * Очередь на запись, общая с визуальным редактором: имя блокировки и ожидание те
 * же, что у MpcVEServices\Handlers\Support\WriteLock. Все секции страницы лежат в
 * одном поле, и без общей очереди две правки затирают друг друга.
 */
class WriteLock
{
    private const WAIT_SECONDS = 10;

    private \modX $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /** @return mixed результат $work */
    public function run(callable $work)
    {
        $name = 'mpcve_' . md5(
            (string)$this->modx->getOption('dbname') . '|' . (string)$this->modx->getOption('table_prefix')
        );
        if (!$this->call('SELECT GET_LOCK(?, ' . self::WAIT_SECONDS . ')', $name)) {
            throw new WriteRefused('busy');
        }
        try {
            return $work();
        } finally {
            $this->call('SELECT RELEASE_LOCK(?)', $name);
        }
    }

    private function call(string $sql, string $name): bool
    {
        $stmt = $this->modx->prepare($sql);
        if (!$stmt || !$stmt->execute([$name])) {
            return false;
        }
        $result = (int)$stmt->fetchColumn();
        $stmt->closeCursor();
        return $result === 1;
    }
}
