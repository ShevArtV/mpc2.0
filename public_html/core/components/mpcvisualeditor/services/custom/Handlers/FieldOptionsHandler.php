<?php

namespace MpcVEServices\Handlers;


/**
 * Экшен fields/options: резолвит опции listbox/option/checkbox-поля в
 * [{label, value}, …]. Два источника:
 *   • TV (request.tv = имя) — берём modTemplateVar.elements;
 *   • секционное поле (request.raw = строка elements, напр. из data-mpc-values) —
 *     резолвим переданную строку (закрывает @SELECT, который фронт не парсит сам).
 *
 * Резолв повторяет нативный рендер listbox (modTemplateVarInputRenderListbox):
 * processBindings (@SELECT/@CHUNK/@INHERIT/…) → parseInputOptions → пары
 * "text==value" (explode по "=="; нет правой части → value=label). Для @SELECT
 * parseInputOptions отдаёт массив строк, поэтому каждая строка-запись приводится
 * к {label,value} по колонкам (text/name/… → подпись, value/id → значение).
 */
class FieldOptionsHandler extends BaseHandler
{


    public function handle(array $request): array
    {
        $rid = $this->pageId($request);
        if (!(new PermissionChecker($this->modx))->canViewResource($rid)) {
            return $this->deny();
        }
        $tvName = is_string($request['tv'] ?? null) ? trim($request['tv']) : '';
        $raw = is_string($request['raw'] ?? null) ? $request['raw'] : '';

        if ($tvName !== '') {
            // Привязки (@SELECT, @CHUNK, …) исполняются только у TV, которую можно править
            // на этой странице: её опции задал администратор, а не запрос.
            $tv = (new Support\EditableTv($this->modx))->find($tvName, $rid);
            if (!$tv) {
                return $this->deny();
            }
            return $this->ok('', [
                'options' => $this->toOptions($tv, $tv->processBindings((string)$tv->get('elements'), $rid)),
            ]);
        }
        if ($raw === '') {
            return $this->err('Не задан источник опций (tv|raw)');
        }
        // Список из разметки секции («Label==value||…») приходит из запроса: только
        // разбираем его, привязки не исполняем никогда.
        if (strpos(ltrim($raw), '@') === 0) {
            return $this->deny();
        }
        return $this->ok('', ['options' => $this->toOptions($this->modx->newObject('modTemplateVar'), $raw)]);
    }

    /**
     * Готовый список опций (строка или выборка) → [{label,value}].
     *
     * @param mixed $source
     */
    private function toOptions(\modTemplateVar $tv, $source): array
    {
        $parsed = $tv->parseInputOptions($source);
        if (!is_array($parsed)) {
            return [];
        }
        $out = [];
        foreach ($parsed as $option) {
            if (is_array($option)) {
                // @SELECT-запись (FETCH_ASSOC). Подпись — первая «текстовая» колонка,
                // значение — value/id; иначе [0]=подпись, [1]=значение.
                $label = $this->pick($option, ['text', 'name', 'pagetitle', 'title', 'menutitle', 'label']);
                $value = $this->pick($option, ['value', 'id']);
                $vals = array_values($option);
                if ($label === null) {
                    $label = isset($vals[0]) ? (string)$vals[0] : '';
                }
                if ($value === null) {
                    $value = isset($vals[1]) ? (string)$vals[1] : $label;
                }
            } else {
                $s = trim((string)$option);
                if ($s === '') {
                    continue;
                }
                $pair = explode('==', $s, 2);
                $label = trim($pair[0]);
                $value = isset($pair[1]) ? trim($pair[1]) : $label;
            }
            $out[] = ['label' => $label, 'value' => $value];
        }
        return $out;
    }

    /** Первое присутствующее значение по списку ключей-кандидатов или null. */
    private function pick(array $row, array $keys): ?string
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $row)) {
                return (string)$row[$k];
            }
        }
        return null;
    }
}
