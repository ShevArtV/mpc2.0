<?php

namespace MpcServices\Handlers\Support;

/**
 * Права менеджера на конкретный ресурс.
 *
 * MODX выбирает правила доступа по ТЕКУЩЕМУ контексту, а процессоры пакета
 * всегда работают в mgr. Поэтому политика ресурса проверяется и в админке, и в
 * контексте самого ресурса. Право сохранять документы — действие менеджера: как
 * и ядро при сохранении ресурса, спрашиваем его в админке.
 */
class ResourceAccess
{
    private const MANAGER = 'mgr';

    private \modX $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    public function canSave(int $rid): bool
    {
        return $this->check($rid, ['save'], 'save_document');
    }

    public function canRead(int $rid): bool
    {
        return $this->check($rid, ['view', 'load'], '');
    }

    /** @param string[] $policies достаточно любой из них, но в каждом контексте */
    private function check(int $rid, array $policies, string $permission): bool
    {
        if (!$this->modx->user || !$this->modx->user->isAuthenticated(self::MANAGER)) {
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
        foreach (array_unique([$context, self::MANAGER]) as $key) {
            if (!$this->inContext($key, function () use ($rid, $policies) {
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
