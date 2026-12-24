<?php

namespace MpcVEServices\Handlers;

use MpcVEServices\Handlers\Support\ConflictDetector;
use MpcVEServices\Handlers\Support\EditScope;
use MpcVEServices\Handlers\Support\WriteLock;

/**
 * База обработчиков, которые меняют контент: очередь записи, проверка чужих правок и
 * запись в журнал. Всё содержимое правки выполняется внутри exclusively().
 */
abstract class WritingHandler extends BaseHandler
{
    protected function exclusively(callable $work): array
    {
        return (new WriteLock($this->modx))->run($work) ?? $this->deny('mpcve_err_busy');
    }

    /**
     * Отказ, если правка затрёт чужую; null — можно писать. Без rev (старая вкладка,
     * сторонний клиент) сравнивать не с чем, правка проходит как раньше.
     */
    protected function conflict(array $request, EditScope $scope, int $targetId): ?array
    {
        if (!isset($request['rev']) || !is_scalar($request['rev']) || !ctype_digit((string)$request['rev'])) {
            return null;
        }
        $found = (new ConflictDetector(new ChangeLog($this->modx)))
            ->find($scope, $targetId, (int)$request['rev'], $this->client($request));
        if ($found === null) {
            return null;
        }
        $hard = $found['level'] === EditScope::HARD;
        if (!$hard && !empty($request['force'])) {
            return null;
        }
        $key = $hard ? 'mpcve_err_conflict_reload' : 'mpcve_err_conflict';
        return [
            'success' => false,
            'message' => (string)$this->modx->lexicon($key, ['user' => $found['user']]),
            'data'    => ['code' => 'conflict', 'hard' => $hard, 'user' => $found['user']],
        ];
    }

    /**
     * Запись журнала от имени текущего менеджера.
     *
     * @param array $address адрес для отката и сравнения с чужими правками
     */
    protected function journal(array $request, array $entry, array $address = []): void
    {
        $user = $this->modx->user;
        $address['client'] = $this->client($request);
        $address['culture_scope'] = $this->culture();
        (new ChangeLog($this->modx))->add($entry + [
            'user_id'  => (int)($user ? $user->get('id') : 0),
            'username' => (string)($user ? $user->get('username') : ''),
            'address'  => json_encode(array_filter($address, static function ($v) {
                return $v !== '';
            }), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /** Язык правки: с лексиконами тексты разных языков друг другу не мешают. */
    protected function culture(): string
    {
        return $this->modx->getOption('mpc_use_lexicons', null, false)
            && class_exists('\\MpcServices\\Handlers\\Support\\Culture')
            ? (string)\MpcServices\Handlers\Support\Culture::resolve($this->modx) : '';
    }

    /** Метка вкладки редактора: отличает свои правки от чужих, прав не даёт. */
    private function client(array $request): string
    {
        $client = $request['client'] ?? '';
        return is_string($client) && preg_match('/^[a-z0-9-]{1,40}$/i', $client) ? $client : '';
    }
}
