<?php

namespace MpcVEServices\Handlers\Support;

/**
 * Права на конкретный ресурс.
 *
 * MODX выбирает правила доступа по ТЕКУЩЕМУ контексту, поэтому один и тот же вопрос
 * «можно ли сохранить ресурс 5» в разных контекстах даёт разные ответы. Здесь ответ
 * не зависит от того, из какого контекста пришёл запрос: сохранение проверяется как в
 * админке (save группы ресурсов и save_document — в mgr), право редактора и видимость
 * страницы — в контексте самого ресурса.
 */
class ResourceAccess
{
    private const MANAGER = 'mgr';
    public const GLOBAL_PERMISSION = 'mpcve_edit_global';

    private \modX $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /** Правка ресурса: страница видна редактору, и админка дала бы её сохранить. */
    public function canEdit(int $rid): bool
    {
        return $this->check($rid, [$this->editPermission()]) && $this->canSave($rid);
    }

    /** Правка общего ресурса (страница-тип, статичные блоки): дополнительно mpcve_edit_global. */
    public function canEditShared(int $rid): bool
    {
        return $this->check($rid, [$this->editPermission(), self::GLOBAL_PERMISSION])
            && $this->canSave($rid)
            && $this->hasPermission(self::GLOBAL_PERMISSION);
    }

    /** Просмотр страницы в редакторе. */
    public function canView(int $rid): bool
    {
        return $this->check($rid, [$this->editPermission()]);
    }

    /** Чтение общего ресурса, из которого страница наследует секции: достаточно политики. */
    public function canViewShared(int $rid): bool
    {
        return $this->check($rid, []);
    }

    /** Есть ли у менеджера право; $context — где спрашиваем (null — текущий). */
    public function hasPermission(string $permission, ?string $context = null): bool
    {
        if (!$this->isManager()) {
            return false;
        }
        if ($this->modx->user->get('sudo')) {
            return true;
        }
        if ($context === null) {
            return (bool)$this->modx->hasPermission($permission);
        }
        return (bool)$this->inContext($context, function () use ($permission) {
            return $this->modx->hasPermission($permission);
        });
    }

    /**
     * Запись ресурса по правам админки: ядро при save() спрашивает политику по текущему
     * контексту, а запрос редактора приходит с сайта. Вызывать только после canEdit().
     *
     * @return mixed результат $write
     */
    public function asManager(callable $write)
    {
        return $this->inContext(self::MANAGER, $write);
    }

    public function isManager(): bool
    {
        return $this->modx->user && $this->modx->user->isAuthenticated(self::MANAGER);
    }

    /** Контекст ресурса напрямую из таблицы: getObject сам отсекает по правам. */
    public function contextOf(int $rid): ?string
    {
        if ($rid <= 0) {
            return null;
        }
        $stmt = $this->modx->prepare(
            'SELECT context_key FROM ' . $this->modx->getTableName('modResource') . ' WHERE id = ?'
        );
        if (!$stmt || !$stmt->execute([$rid])) {
            return null;
        }
        $key = $stmt->fetchColumn();
        return $key === false ? null : (string)$key;
    }

    /** Как процессор админки: право save_document и политика save группы ресурсов — в mgr. */
    private function canSave(int $rid): bool
    {
        return $this->hasPermission('save_document', self::MANAGER)
            && ($this->modx->user->get('sudo') || $this->inContext(self::MANAGER, function () use ($rid) {
                return $this->policyAllows($rid, ['save']);
            }));
    }

    /**
     * Ресурс виден и на сайте, и в админке, а в его контексте есть все права.
     *
     * @param string[] $permissions
     */
    private function check(int $rid, array $permissions): bool
    {
        if (!$this->isManager()) {
            return false;
        }
        $context = $this->contextOf($rid);
        if ($context === null) {
            return false;
        }
        if ($this->modx->user->get('sudo')) {
            return true;
        }
        foreach ($permissions as $permission) {
            if (!$this->hasPermission($permission, $context)) {
                return false;
            }
        }
        foreach (array_unique([$context, self::MANAGER]) as $key) {
            if (!$this->inContext($key, function () use ($rid) {
                return $this->policyAllows($rid, ['view', 'load']);
            })) {
                return false;
            }
        }
        return true;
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

    /**
     * Выполняет $check так, будто текущий контекст — $key. Настройки и сессия не
     * переключаются: подменяется только контекст, по которому ядро выбирает ACL.
     *
     * @return mixed false, если такого контекста нет
     */
    private function inContext(string $key, callable $check)
    {
        $current = $this->modx->context;
        if ($current && $current->get('key') === $key) {
            return $check();
        }
        $target = $this->modx->getContext($key);
        if (!$target) {
            return false;
        }
        $this->modx->context = $target;
        try {
            return $check();
        } finally {
            $this->modx->context = $current;
        }
    }

    private function editPermission(): string
    {
        return (string)$this->modx->getOption('mpcve_permission', null, 'mpcve_edit') ?: 'mpcve_edit';
    }
}
