<?php
/**
 * Резолвер: страница «Типы страниц» — контейнер типов (класс mpcTypeCollection).
 *
 * Своей считается страница, на которую указывает mpc_static_block_page_id, затем любая
 * страница класса mpcTypeCollection, затем корневая page-types в контексте web. После удаления
 * пакета контейнер становится обычным документом: класс возвращается ему, только если под ним
 * есть типы страниц или он пуст. Чужие страницы с тем же псевдонимом не меняются.
 *
 * Шаблон и привязку ID к настройкам делает 4systemsettings.
 *
 * @var xPDOTransport $transport
 * @var array $options
 * @var modX $modx
 */
$modx =& $transport->xpdo;

$action = $options[xPDOTransport::PACKAGE_ACTION] ?? null;
if ($action !== xPDOTransport::ACTION_INSTALL && $action !== xPDOTransport::ACTION_UPGRADE) {
    return true;
}

$collection = 'mpcTypeCollection';
$document   = 'modDocument';
$content    = $modx->getTableName('modResource');

$hasTypes = static function (int $id) use ($modx, $content): bool {
    $types = $modx->prepare('SELECT COUNT(*) FROM ' . $content . ' WHERE parent = ? AND id IN (SELECT id FROM '
        . $modx->getTableName('mpcTypeData') . ')');
    return $types && $types->execute([$id]) && $types->fetchColumn() > 0;
};
$isOwn = static function ($page, bool $byAlias) use ($collection, $document, $hasTypes): bool {
    if (!$page) {
        return false;
    }
    if ($page->get('class_key') === $collection) {
        return true;
    }
    return $page->get('class_key') === $document
        && ($hasTypes((int)$page->get('id')) || ($byAlias && !$page->get('parent') && trim((string)$page->get('content')) === ''));
};

$setting = $modx->getObject('modSystemSetting', ['key' => 'mpc_static_block_page_id']);
$id      = $setting ? (int)$setting->get('value') : 0;
$page    = $id ? $modx->getObject('modResource', ['id' => $id]) : null;
if (!$isOwn($page, false)) {
    $page = $modx->getObject('modResource', ['class_key' => $collection]);
}
$sameAlias = null;
if (!$page) {
    $sameAlias = $modx->getObject('modResource', ['alias' => 'page-types', 'context_key' => 'web']);
    $page      = $isOwn($sameAlias, true) ? $sameAlias : null;
}

if ($page) {
    if ($page->get('class_key') !== $collection) {
        $modx->prepare('UPDATE ' . $content . ' SET class_key = ? WHERE id = ?')->execute([$collection, $page->get('id')]);
    }
    $modx->log(modX::LOG_LEVEL_INFO, '[MPC] Страница «Типы страниц» уже есть (#' . $page->get('id') . ')');
    return true;
}

$alias = $sameAlias ? 'mpc-page-types' : 'page-types';
$page  = $modx->newObject($collection);
$page->fromArray([
    'pagetitle'    => 'Типы страниц',
    'alias'        => $alias,
    'context_key'  => 'web',
    'parent'       => 0,
    'template'     => 0,
    'published'    => false,
    'hidemenu'     => true,
    'richtext'     => false,
    'content'      => '',
    'uri'          => $alias,
    'uri_override' => false,
    'createdon'    => time(),
], '', true, true);
if ($page->save()) {
    $modx->log(modX::LOG_LEVEL_INFO, '[MPC] Создана страница «Типы страниц» (#' . $page->get('id') . ')');
} else {
    $modx->log(modX::LOG_LEVEL_ERROR, '[MPC] Не удалось создать страницу «Типы страниц»');
}

return true;
