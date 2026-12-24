<?php

namespace MpcVEServices\Handlers\Support;

/**
 * Очередь на запись: «проверить → прочитать прежнее → записать → занести в журнал»
 * выполняется целиком, иначе две одновременные правки затирают друг друга — все секции
 * страницы лежат в одном поле. Держит сервер БД: при обрыве запроса снимается сама.
 */
class WriteLock
{
    private const WAIT_SECONDS = 10;

    private \modX $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * @return array|null результат $work; null — очередь не дождались, ничего не записано
     */
    public function run(callable $work): ?array
    {
        $name = 'mpcve_' . md5(
            (string)$this->modx->getOption('dbname') . '|' . (string)$this->modx->getOption('table_prefix')
        );
        if (!$this->call('SELECT GET_LOCK(?, ' . self::WAIT_SECONDS . ')', $name)) {
            return null;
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
