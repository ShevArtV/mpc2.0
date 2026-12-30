<?php

namespace MpcServices\Handlers\Support;

/**
 * Права менеджера на конкретный ресурс.
 *
 * MODX выбирает правила доступа по ТЕКУЩЕМУ контексту, а процессоры пакета
 * всегда работают в mgr. Сохранение — действие менеджера: право и политику `save`
 * спрашиваем в админке, как ядро. В контексте страницы достаточно просмотра, но
 * он обязателен: по одной админке чужой контекст неотличим от своего.
 */
class ResourceAccess
{
    private const MANAGER = 'mgr';
    private const VIEW    = ['view', 'load'];

    private \modX $modx;
    private bool $needsSession;

    /** @param bool $needsSession false — вызов возможен и без входа в админку (mxApi): решают права пользователя в ней */
    public function __construct(\modX $modx, bool $needsSession = true)
    {
        $this->modx = $modx;
        $this->needsSession = $needsSession;
    }

    public function canSave(int $rid): bool
    {
        return $this->check($rid, ['save'], 'save_document');
    }

    public function canRead(int $rid): bool
    {
        return $this->check($rid, self::VIEW, '');
    }

    /** @param string[] $manager политики в админке, достаточно любой; в контексте страницы — просмотр */
    private function check(int $rid, array $manager, string $permission): bool
    {
        if (!$this->modx->user || ($this->needsSession && !$this->modx->user->isAuthenticated(self::MANAGER))) {
            return false;
        }
        $context = $this->contextOf($rid);
        if ($context === null) {
            return false;
        }
        if ($this->modx->user->get('sudo')) {
            return true;
        }
        if ($permission !== '' && !$this->inContext(self::MANAGER, function () use ($permission) {
            return $this->modx->hasPermission($permission);
        })) {
            return false;
        }
        // Порядок важен: у страницы самой админки остаются политики менеджера.
        foreach ([$context => self::VIEW, self::MANAGER => $manager] as $key => $policies) {
            if (!$this->inContext((string)$key, function () use ($rid, $policies) {
                return $this->policyAllows($rid, $policies);
            })) {
                return false;
            }
        }
        return true;
    }

    /** Напрямую из таблицы: getObject сам отсекает по правам. */
    private function contextOf(int $rid): ?string
    {
        $stmt = $this->modx->prepare(
            'SELECT context_key FROM ' . $this->modx->getTableName('modResource') . ' WHERE id = ?'
        );
        if ($rid <= 0 || !$stmt || !$stmt->execute([$rid])) {
            return null;
        }
        $key = $stmt->fetchColumn();
        return $key === false ? null : (string)$key;
    }

    private function policyAllows(int $rid, array $policies): bool
    {
        $resource = $this->modx->getObject('modResource', $rid);
        if (!$resource) {
            return false;
        }
        foreach ($policies as $policy) {
            if ($resource->checkPolicy($policy)) {
                return true;
            }
        }
        return false;
    }

    /** Подменяется только контекст, по которому ядро выбирает ACL. */
    private function inContext(string $key, callable $check): bool
    {
        $current = $this->modx->context;
        $target  = $current && $current->get('key') === $key ? $current : $this->modx->getContext($key);
        if (!$target) {
            return false;
        }
        $this->modx->context = $target;
        try {
            return (bool)$check();
        } finally {
            $this->modx->context = $current;
        }
    }
}
