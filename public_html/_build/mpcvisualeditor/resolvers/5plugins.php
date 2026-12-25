<?php
/**
 * Резолвер: код плагина и привязка к событию при обновлении, удаление плагина вместе с пакетом.
 *
 * Архив существующий плагин не перезаписывает: выключенность и приоритет события —
 * настройки сайта. Поэтому код обновляется здесь, и здесь же плагин удаляется.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */
if (!$transport->xpdo) {
    return true;
}
$modx   = $transport->xpdo;
$plugin = $modx->getObject('modPlugin', ['name' => 'mpcVisualEditor']);
if (!$plugin) {
    return true;
}
if ($options[xPDOTransport::PACKAGE_ACTION] === xPDOTransport::ACTION_UNINSTALL) {
    $plugin->remove();
    return true;
}

$file = $modx->getOption('core_path') . 'components/mpcvisualeditor/elements/plugins/plugin.mpcvisualeditor.php';
$code = is_file($file) ? trim((string)preg_replace('/\A\s*<\?php/', '', (string)file_get_contents($file))) : '';
if ($code === '') {
    $modx->log(modX::LOG_LEVEL_ERROR, '[mpcVE] Код плагина не обновлён: не прочитан ' . $file);
} elseif (!$plugin->get('static') && trim((string)$plugin->get('plugincode')) !== $code) {
    $plugin->set('plugincode', $code);
    if (!$plugin->save()) {
        $modx->log(modX::LOG_LEVEL_ERROR, '[mpcVE] Код плагина не обновлён: база не приняла запись');
    }
}

$key = ['pluginid' => (int)$plugin->get('id'), 'event' => 'OnWebPagePrerender'];
if (!$modx->getObject('modPluginEvent', $key)) {
    $event = $modx->newObject('modPluginEvent');
    $event->fromArray($key + ['priority' => 0, 'propertyset' => 0], '', true, true);
    $event->save();
}

return true;
