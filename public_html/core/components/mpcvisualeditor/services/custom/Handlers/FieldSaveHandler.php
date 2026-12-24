<?php

namespace MpcVEServices\Handlers;

use MpcVEServices\Handlers\Support\AddressGuard;
use MpcVEServices\Handlers\Support\CurrentValue;
use MpcVEServices\Handlers\Support\EditableTv;
use MpcVEServices\Handlers\Support\EditScope;

/**
 * Экшен field/save: сохранение значения одного поля по адресу (rfield, tv, field, lexicon).
 * Запись делает mpc (Mpcve::writeField → FieldWriter); здесь — право на ресурс, в который
 * она уйдёт, чужие правки и журнал.
 */
class FieldSaveHandler extends WritingHandler
{
    public function handle(array $request): array
    {
        return $this->exclusively(function () use ($request) {
            return $this->save($request);
        });
    }

    private function save(array $request): array
    {
        $value = $request['value'] ?? '';
        $guard = new AddressGuard($this->modx, $this->mpcve);
        $checked = $guard->field($request['address'] ?? null, $this->pageId($request), $value);
        if ($checked === null) {
            return $this->deny($guard->error);
        }
        $address = $checked->address;
        $scope = EditScope::field($address + ['culture_scope' => $this->culture()]);
        $conflict = $this->conflict($request, $scope, $checked->target->resourceId);
        if ($conflict !== null) {
            return $conflict;
        }

        $old = (new CurrentValue($this->modx, $this->mpcve))->read($checked);
        $res = $this->mpcve->writeField($address, $value);
        if (empty($res['success'])) {
            return $res;
        }
        $this->journal($request, [
            'resource_id' => $address['resourceId'],
            'action'      => 'field',
            'section'     => (string)($address['section'] ?? ''),
            'field'       => $address['fieldName'],
            'old_value'   => $old,
            'new_value'   => is_scalar($value) ? (string)$value : json_encode($value, JSON_UNESCAPED_UNICODE),
            // Привязку TV (@SELECT …) с витрины не вернуть: редактор такие значения не пишет.
            'revertable'  => $old !== null && !($address['type'] === 'tv' && (new EditableTv($this->modx))->holdsBinding($address['fieldName'], $old)) ? 1 : 0,
        ], $checked->forJournal());
        return $res;
    }
}
