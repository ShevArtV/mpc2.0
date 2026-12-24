<?php
/**
 * Resolver: регистрирует permissions `mpcve_edit` и `mpcve_edit_global`.
 * Install — добавляет недостающие, uninstall — удаляет. Upgrade выдаёт только право,
 * которого шаблон ещё не знал: снятое администратором вручную обновление не вернёт.
 * mpcve_edit_global — право на правку ГЛОБАЛЬНЫХ данных (настройки data-mpc-info,
 * контакты) из фронт-редактора.
 *
 * Два шага, и первый важнее второго:
 *   1) регистрация обоих прав как `modAccessPermission` в шаблоне политики —
 *      админка MODX при сохранении политики пишет только права, известные её
 *      шаблону, и незнакомые ключи молча вычищает. Без шага 1 права живут ровно
 *      до первого сохранения политики через админку;
 *   2) выдача прав политике `Administrator`.
 *
 * Поле `modAccessPolicy.data` объявлено с phptype=json: `get('data')` отдаёт уже
 * МАССИВ, `set('data', $array)` кодирует сам. Прогонять его через json_decode()
 * нельзя — вернётся null, и политика сохранится с одними лишь правами пакета,
 * потеряв все остальные.
 *
 * @var xPDOTransport $transport
 * @var array $options
 * @var modX $modx
 */

if (!$transport->xpdo) {
    return true;
}

$modx =& $transport->xpdo;
$permissionNames = array(
    'mpcve_edit' => 'Правка страниц на сайте (mpcVisualEditor)',
    'mpcve_edit_global' => 'Правка общих данных на сайте: настройки, контакты, общие блоки (mpcVisualEditor)',
);
$policyName = 'Administrator';
$templateName = 'AdministratorTemplate';

/** @var modAccessPolicy $policy */
$policy = $modx->getObject('modAccessPolicy', array('name' => $policyName));
if (!$policy) {
    $modx->log(modX::LOG_LEVEL_WARN, "Policy '{$policyName}' not found — skipping mpcve permissions");
    return true;
}

/* Шаблон берём у самой политики: на сайтах с переименованным шаблоном поиск по
   имени промахнётся, а связь политика→шаблон верна всегда. */
$template = $policy->getOne('Template');
if (!$template) {
    $template = $modx->getObject('modAccessPolicyTemplate', array('name' => $templateName));
}
$templateId = $template ? (int)$template->get('id') : 0;

$action = $options[xPDOTransport::PACKAGE_ACTION];
/* Права, которые выдаём политике: при обновлении — только новые для шаблона. */
$grant = array();

/* Шаг 1: права в шаблоне политик. */
if ($templateId) {
    foreach ($permissionNames as $name => $description) {
        /** @var modAccessPermission $permission */
        $permission = $modx->getObject('modAccessPermission', array(
            'template' => $templateId,
            'name' => $name,
        ));

        if ($action === xPDOTransport::ACTION_INSTALL || $action === xPDOTransport::ACTION_UPGRADE) {
            if (!$permission || $action === xPDOTransport::ACTION_INSTALL) {
                $grant[] = $name;
            }
            if ($permission) {
                if ($permission->get('description') === $name) { // подпись прежних версий
                    $permission->set('description', $description);
                    $permission->save();
                }
                continue;
            }
            $permission = $modx->newObject('modAccessPermission');
            $permission->fromArray(array(
                'template' => $templateId,
                'name' => $name,
                /* Коробочные права держат здесь ключ лексикона; у пакетного описанием
                   служит понятная человеку строка. */
                'description' => $description,
                'value' => 1,
            ));
            if ($permission->save()) {
                $modx->log(modX::LOG_LEVEL_INFO, "Registered '{$name}' permission in policy template #{$templateId}");
            } else {
                $modx->log(modX::LOG_LEVEL_WARN, "Failed to register '{$name}' permission in policy template #{$templateId}");
            }
        } elseif ($action === xPDOTransport::ACTION_UNINSTALL && $permission) {
            if ($permission->remove()) {
                $modx->log(modX::LOG_LEVEL_INFO, "Removed '{$name}' permission from policy template #{$templateId}");
            }
        }
    }
} else {
    $grant = array_keys($permissionNames);
    $modx->log(modX::LOG_LEVEL_WARN, "Policy template for '{$policyName}' not found — mpcve permissions may be wiped on the next policy save");
}

/* Шаг 2: права в политиках. Выдаём только Administrator; при удалении убираем у всех
   политик шаблона, иначе ключи остались бы в тех, кому права выдал администратор. */
$policies = array($policy);
if ($action === xPDOTransport::ACTION_UNINSTALL) {
    $grant = array();
    if ($templateId) {
        $policies = $modx->getCollection('modAccessPolicy', array('template' => $templateId));
    }
}
foreach ($policies as $item) {
    $data = $item->get('data');
    $before = is_array($data) ? $data : json_decode((string)$data, true);
    $before = is_array($before) ? $before : array();
    $after = $action === xPDOTransport::ACTION_UNINSTALL
        ? array_diff_key($before, $permissionNames)
        : $before + array_fill_keys($grant, true);
    if ($after !== $before) {
        $item->set('data', $after);
        $item->save();
        $modx->log(modX::LOG_LEVEL_INFO, "Updated mpcve permissions in '{$item->get('name')}' policy");
    }
}

return true;
