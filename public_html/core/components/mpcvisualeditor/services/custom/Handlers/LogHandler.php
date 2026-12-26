<?php

namespace MpcVEServices\Handlers;

use MpcVEServices\Handlers\Support\AddressGuard;
use MpcVEServices\Handlers\Support\CurrentValue;
use MpcVEServices\Handlers\Support\EditableTv;
use MpcVEServices\Handlers\Support\EditScope;
use MpcVEServices\Handlers\Support\ResourceAccess;
use MpcVEServices\Handlers\Support\TargetResolver;

/**
 * Экшены log/list и log/revert: просмотр журнала изменений ресурса и откат правки поля
 * или строк. Откатывается запись с сохранённым прежним значением (revertable=1);
 * операции с секциями — только аудит.
 */
class LogHandler extends WritingHandler
{
    public function list(array $request): array
    {
        $rid = $this->pageId($request);
        if ($rid <= 0) {
            return $this->err('resourceId required');
        }
        if (!(new ResourceAccess($this->modx))->canView($rid)) {
            return $this->deny();
        }
        $limit = is_scalar($request['limit'] ?? null) ? (int)$request['limit'] : 100;
        $entries = [];
        $readable = [];
        foreach ((new ChangeLog($this->modx))->listFor($rid, $limit) as $r) {
            // source (editor|admin) и level (resource|type|global) лежат в address.
            $addr = json_decode((string)($r['address'] ?? ''), true);
            $addr = is_array($addr) ? $addr : [];
            $level = TargetResolver::normalizeLevel($addr['level'] ?? null) ?? TargetResolver::GLOBAL_LEVEL;
            if (!isset($readable[$level])) {
                $readable[$level] = $level === TargetResolver::RESOURCE || $this->canRead($level, $rid);
            }
            if (!$readable[$level]) {
                continue;
            }
            $entries[] = [
                'id'         => (int)$r['id'],
                'user'       => (string)$r['username'],
                'action'     => (string)$r['action'],
                'section'    => (string)$r['section'],
                'field'      => (string)$r['field'],
                'old'        => $r['old_value'],
                'new'        => $r['new_value'],
                'source'     => (string)($addr['source'] ?? 'editor'),
                'level'      => (string)($addr['level'] ?? ''),
                'revertable' => ((int)$r['revertable'] === 1 && (int)$r['reverted'] === 0),
                'reverted'   => ((int)$r['reverted'] === 1),
                'ts'         => (int)$r['created_on'],
            ];
        }
        return $this->ok('', ['entries' => $entries]);
    }

    public function revert(array $request): array
    {
        return $this->exclusively(function () use ($request) {
            return $this->applyRevert($request);
        });
    }

    private function applyRevert(array $request): array
    {
        $id = is_scalar($request['id'] ?? null) ? (int)$request['id'] : 0;
        $log = new ChangeLog($this->modx);
        $entry = $id > 0 ? $log->get($id) : null;
        if (!$entry) {
            return $this->err('запись не найдена');
        }
        if ((int)$entry['revertable'] !== 1 || (int)$entry['reverted'] === 1
            || !in_array($entry['action'], ['field', 'row'], true)) {
            return $this->err('эта запись не откатывается');
        }

        $isRow = $entry['action'] === 'row';
        $guard = new AddressGuard($this->modx, $this->mpcve);
        $pageId = (int)$entry['resource_id'];
        $checked = $isRow
            ? $guard->row((string)$entry['address'], $pageId)
            : $guard->field((string)$entry['address'], $pageId, $entry['old_value']);
        if ($checked === null) {
            return $this->deny($guard->error);
        }
        // Всё, что поменяли в том же месте после этой записи, откат затёр бы молча.
        // Метка вкладки здесь не нужна: свои поздние правки тоже считаются.
        $scope = $isRow ? EditScope::row($checked->address)
            : EditScope::field($checked->address + ['culture_scope' => $this->culture()]);
        $conflict = $this->conflict(
            ['rev' => $id, 'force' => $request['force'] ?? ''],
            $scope,
            $checked->target->resourceId
        );
        if ($conflict !== null) {
            return $conflict;
        }
        return $isRow ? $this->revertRows($request, $log, $entry, $checked)
            : $this->revertField($request, $log, $entry, $checked);
    }

    /** Поле-список возвращается к снимку до операции целиком. */
    private function revertRows(array $request, ChangeLog $log, array $entry, Support\CheckedAddress $checked): array
    {
        $address = $checked->forJournal();
        $res = $this->mpcve->restoreRows($address, json_decode((string)$entry['old_value'], true));
        if (empty($res['success'])) {
            return $res;
        }
        $log->markReverted((int)$entry['id']);
        $this->journal($request, [
            'resource_id' => $checked->address['resourceId'],
            'action'      => 'row',
            'section'     => $address['section'],
            'field'       => $address['parentField'],
            'new_value'   => 'откат: поле восстановлено',
            'revertable'  => 0,
        ], $address);
        return $this->ok('Откат выполнен');
    }

    private function revertField(array $request, ChangeLog $log, array $entry, Support\CheckedAddress $checked): array
    {
        $values = new CurrentValue($this->modx, $this->mpcve);
        $old = $values->restorable($checked, (string)$entry['old_value']);
        if ($old === null) {
            return $this->err('эта запись не откатывается: прежний текст в ней не сохранён, верните его вручную');
        }
        $isTv = $checked->address['type'] === 'tv';
        $tvs = new EditableTv($this->modx);
        if ($isTv && $tvs->holdsBinding($checked->address['fieldName'], $old)) {
            return $this->deny('mpcve_err_tv_command');
        }
        $current = $values->read($checked);
        $res = $this->mpcve->writeField($checked->address, $old);
        if (empty($res['success'])) {
            return $res;
        }
        $log->markReverted((int)$entry['id']);
        // Сам откат — новая запись, её тоже можно откатить.
        $isBinding = $isTv && $tvs->holdsBinding($checked->address['fieldName'], $current);
        $this->journal($request, [
            'resource_id' => $checked->address['resourceId'],
            'action'      => 'field',
            'section'     => (string)($checked->address['section'] ?? ''),
            'field'       => $checked->address['fieldName'],
            'old_value'   => $current,
            'new_value'   => $old,
            'revertable'  => $current !== null && !$isBinding ? 1 : 0,
        ], $checked->forJournal());
        return $this->ok('Откат выполнен');
    }

    private function canRead(string $level, int $pageId): bool
    {
        $targets = new TargetResolver($this->modx, $this->mpcve);
        return $targets->canRead($targets->at($level, $pageId));
    }
}
