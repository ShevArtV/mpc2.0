<?php

namespace MpcVEServices\Handlers;


/**
 * Экшен config/get: отдаёт фронту декодированный mpc_config ресурса для панели
 * СКРЫТЫХ полей. Скрытые поля (вырезанные `data-mpc-remove` или вспомогательные)
 * не имеют DOM-маркера, но лежат в конфиге — фронт сам вычитает уже видимые.
 *
 * Возвращаем два уровня сразу (один запрос на вход в edit-mode):
 *   - resource — конфиг самого ресурса (нестатичные секции);
 *   - global   — конфиг страницы статичных блоков (static-секции).
 * Уровень секции на фронте определяется как при записи: static → global,
 * иначе → resource (см. fieldAddress в mpcve.js). Запись скрытого поля идёт
 * прежним путём field/save (address с parentField/idx для полей внутри строк).
 */
class ConfigGetHandler extends BaseHandler
{


    public function handle(array $request): array
    {
        $resourceId = $this->pageId($request);
        $targets = new Support\TargetResolver($this->modx, $this->mpcve);
        if (!$targets->canRead($targets->at('resource', $resourceId))) {
            return $this->deny();
        }
        // type — секции ресурса-ТИПА (сайдбар покажет наследуемые секции под замком).
        // На самой странице-типе родительского типа нет → type пустой, isType=true.
        $isType = $this->mpcve->isTypeResource($resourceId);
        $config = ['resource' => [], 'type' => [], 'global' => []];
        $lexicons = $config;
        foreach (array_keys($config) as $level) {
            // Общие секции закрытого для менеджера ресурса не отдаём.
            if (($level === 'type' && $isType) || !$targets->canRead($targets->at($level, $resourceId))) {
                continue;
            }
            $config[$level] = $this->mpcve->readConfig($level, $resourceId)['data']['config'] ?? [];
            $lexicons[$level] = $this->mpcve->readLexicons($level, $resourceId);
        }

        return $this->ok('', ['resourceId' => $resourceId, 'isType' => $isType] + $config + [
            // Карты лексикона по уровням — панель показывает значения, не ключи.
            'lexicons' => $lexicons,
        ]);
    }
}
