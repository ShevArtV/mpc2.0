<?php

namespace MpcServices\Handlers\Support;

/**
 * Очередь на запись, общая с визуальным редактором: имя блокировки то же, что
 * у MpcVEServices\Handlers\Support\WriteLock. Все секции страницы лежат в одном поле, и
 * без общей очереди две правки затирают друг друга. Сколько ждать — mpc_write_lock_wait.
 */
class WriteLock
{
    private const DEFAULT_WAIT = 10;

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
        if (!$this->call('SELECT GET_LOCK(?, ' . $this->wait() . ')', $name)) {
            throw new WriteRefused('busy');
        }
        try {
            return $work();
        } finally {
            $this->call('SELECT RELEASE_LOCK(?)', $name);
        }
    }

    /** Секунды. Отрицательное число MySQL понимает как «ждать вечно», поэтому оно, как и не число, — 10. */
    private function wait(): int
    {
        $wait = $this->modx->getOption('mpc_write_lock_wait', null, self::DEFAULT_WAIT);
        return is_numeric($wait) && $wait >= 0 ? (int)$wait : self::DEFAULT_WAIT;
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
