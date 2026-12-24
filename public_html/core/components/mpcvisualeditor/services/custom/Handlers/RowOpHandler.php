<?php

namespace MpcVEServices\Handlers;

use MpcVEServices\Handlers\Support\AddressGuard;
use MpcVEServices\Handlers\Support\EditScope;

/**
 * Экшен row/op: структурная операция над строками поля-списка (add|delete|move).
 * Принимает address (JSON или массив) + op + idx|fromIdx,toIdx, делегирует в
 * Mpcve::rowOp → MpcServices\Handlers\FieldWriter::writeRowOp.
 */
class RowOpHandler extends WritingHandler
{
    public function handle(array $request): array
    {
        return $this->exclusively(function () use ($request) {
            return $this->apply($request);
        });
    }

    private function apply(array $request): array
    {
        $guard = new AddressGuard($this->modx, $this->mpcve);
        $checked = $guard->row($request['address'] ?? null, $this->pageId($request));
        if ($checked === null) {
            return $this->deny($guard->error);
        }
        $address = $checked->address;
        if (empty($address['op']) || !is_string($address['op'])) {
            return $this->deny('mpcve_err_address');
        }
        $conflict = $this->conflict($request, EditScope::row($address), $checked->target->resourceId);
        if ($conflict !== null) {
            return $conflict;
        }

        $res = $this->mpcve->rowOp($address);
        if (empty($res['success'])) {
            return $res;
        }
        // Откат структурной операции = восстановить поле-список к снимку ДО
        // (FieldWriter вернул его в data.oldRows). Доступен только для top-level
        // списков (без path) — там есть снимок; вложенные → revertable=0.
        $oldRows = $res['data']['oldRows'] ?? null;
        $canRevert = empty($address['path']) && $oldRows !== null;
        $this->journal($request, [
            'resource_id' => $address['resourceId'],
            'action'      => 'row',
            'section'     => $address['section'],
            'field'       => $address['parentField'],
            'old_value'   => $canRevert ? json_encode($oldRows, JSON_UNESCAPED_UNICODE) : null,
            'new_value'   => 'строка: ' . $address['op'],
            'revertable'  => $canRevert ? 1 : 0,
        ], $checked->forJournal());
        return $res;
    }
}
