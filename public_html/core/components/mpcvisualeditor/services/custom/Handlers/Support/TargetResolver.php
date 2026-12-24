<?php

namespace MpcVEServices\Handlers\Support;

use MpcVEServices\Mpcve;

/**
 * Определяет ресурс, который затронет операция, и отвечает, вправе ли менеджер его
 * править или видеть. Правила выбора цели повторяют FieldWriter из mpc: запрос говорит
 * «страница 12, уровень type», а запись уходит в страницу-тип — проверять надо её.
 */
class TargetResolver
{
    public const RESOURCE = 'resource';
    public const TYPE = 'type';
    public const GLOBAL_LEVEL = 'global';

    private const ALIASES = [
        ''         => self::RESOURCE,
        'local'    => self::RESOURCE,
        'resource' => self::RESOURCE,
        'template' => self::TYPE,
        'type'     => self::TYPE,
        'global'   => self::GLOBAL_LEVEL,
    ];

    private \modX $modx;
    private Mpcve $mpcve;
    private ResourceAccess $access;

    public function __construct(\modX $modx, Mpcve $mpcve)
    {
        $this->modx = $modx;
        $this->mpcve = $mpcve;
        $this->access = new ResourceAccess($modx);
    }

    /** Каноническое имя уровня; null — неизвестный уровень, такой адрес не обслуживаем. */
    public static function normalizeLevel($level): ?string
    {
        if ($level === null) {
            return self::RESOURCE;
        }
        return is_string($level) ? (self::ALIASES[$level] ?? null) : null;
    }

    /** Ресурс уровня для страницы; null — такого ресурса нет. */
    public function at(string $level, int $pageId): ?WriteTarget
    {
        switch ($level) {
            case self::GLOBAL_LEVEL:
                $id = $this->staticPageId();
                break;
            case self::TYPE:
                $id = $this->typePageId($pageId);
                break;
            default:
                $id = $pageId;
        }
        return $id > 0 && $this->access->contextOf($id) !== null
            ? new WriteTarget($level, $id, $level !== self::RESOURCE || $this->isSharedPage($id))
            : null;
    }

    /** Страница статичных блоков или страница-тип. */
    private function isSharedPage(int $id): bool
    {
        if ($id === $this->staticPageId()) {
            return true;
        }
        $stmt = $this->modx->prepare(
            'SELECT parent FROM ' . $this->modx->getTableName('modResource') . ' WHERE id = ?'
        );
        // Не смогли узнать — считаем общей: правило строже.
        return !$stmt || !$stmt->execute([$id]) || (int)$stmt->fetchColumn() === $this->staticPageId();
    }

    /**
     * Цель записи поля или строки. Уровень в адресе уже нормализован. Секции на странице
     * нет и выбрано «править тип» — mpc пишет в страницу-тип.
     */
    public function forAddress(array $address): ?WriteTarget
    {
        $pageId = (int)($address['resourceId'] ?? 0);
        $type = (string)($address['type'] ?? 'field');
        if ($type !== 'field') {
            return $this->at(self::RESOURCE, $pageId);
        }
        $level = (string)($address['level'] ?? self::RESOURCE);
        if ($level === self::RESOURCE && ($address['inherit'] ?? '') === self::TYPE
            && !$this->pageHasSection($pageId, (string)($address['section'] ?? ''))) {
            $level = self::TYPE;
        }
        return $this->at($level, $pageId);
    }

    /** Право записи: на страницу запроса и на фактическую цель. */
    public function canWrite(int $pageId, ?WriteTarget $target): bool
    {
        if ($target === null) {
            return false;
        }
        if (!$target->isShared()) {
            return $this->access->canEdit($target->resourceId);
        }
        return $this->access->canEdit($pageId) && $this->access->canEditShared($target->resourceId);
    }

    public function canRead(?WriteTarget $target): bool
    {
        if ($target === null) {
            return false;
        }
        return $target->level !== self::RESOURCE
            ? $this->access->canViewShared($target->resourceId)
            : $this->access->canView($target->resourceId);
    }

    public function staticPageId(): int
    {
        return (int)$this->modx->getOption('mpc_static_block_page_id', null, 1);
    }

    private function typePageId(int $pageId): int
    {
        $table = $this->modx->getTableName('modResource');
        $stmt = $this->modx->prepare(
            "SELECT t.id FROM {$table} p JOIN {$table} t ON t.template = p.template AND t.parent = ?"
            . ' WHERE p.id = ? ORDER BY t.id LIMIT 2'
        );
        if (!$stmt || !$stmt->execute([$this->staticPageId(), $pageId])) {
            return 0;
        }
        $ids = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        // Несколько страниц-типов на шаблон: какую возьмёт mpc, решает порядок строк в БД.
        // Спрашиваем тем же запросом, что и он, чтобы проверить именно её.
        if (count($ids) > 1) {
            return $this->mpcTypePageId($pageId);
        }
        return (int)($ids[0] ?? 0);
    }

    private function mpcTypePageId(int $pageId): int
    {
        $resolver = new \MpcServices\Handlers\LevelResolver($this->modx, $this->staticPageId());
        $resource = $resolver->resolve(self::TYPE, $pageId);
        return $resource ? (int)$resource->get('id') : 0;
    }

    public function pageHasSection(int $pageId, string $section): bool
    {
        $read = $this->mpcve->readConfig(self::RESOURCE, $pageId);
        foreach ((array)($read['data']['config'] ?? []) as $item) {
            if (is_array($item) && (($item['section_name'] ?? null) === $section
                || ($item['MIGX_formname'] ?? null) === $section)) {
                return true;
            }
        }
        return false;
    }
}
