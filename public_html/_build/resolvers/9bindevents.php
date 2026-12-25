<?php
/**
 * Resolver: гарантирует привязку плагина MigxPageConfigurator ко ВСЕМ нужным
 * системным событиям.
 *
 * Существующий плагин архив не перезаписывает: выключенность и приоритеты событий —
 * настройки сайта. Код плагина обновляется здесь.
 *
 * Зачем: MODX при UPGRADE НЕ до-создаёт привязки
 * modPluginEvent для НОВЫХ событий, если плагин уже существует (в build.php
 * PluginEvents пакуются с PRESERVE_KEYS=true, а pluginid на этапе сборки = 0).
 * Из-за этого, например, OnMODXInit (регистрация модели mpcType/
 * mpcTypeCollection — без неё новые типы ресурсов «не видны» в дереве) не
 * появлялся после обновления пакета. Здесь добираем недостающие привязки
 * идемпотентно — существующие не трогаем.
 *
 * Список событий держать в синхроне с _build/elements/plugins.php.
 *
 * @var xPDOTransport $transport
 * @var array $options
 * @var modX $modx
 */

if (!$transport->xpdo) {
    return true;
}

$modx =& $transport->xpdo;

switch ($options[xPDOTransport::PACKAGE_ACTION]) {
    case xPDOTransport::ACTION_INSTALL:
    case xPDOTransport::ACTION_UPGRADE:
        $requiredEvents = [
            'OnBeforeDocFormSave',
            'OnCacheUpdate',
            'OnContextSave',
            'OnDocFormDelete',
            'OnDocFormSave',
            'OnGetFormParams',
            'OnHandleRequest',
            'OnLoadWebDocument',
            'OnMODXInit',
            'OnResourceUndelete',
            'pdoToolsOnFenomInit',
        ];

        /** @var modPlugin $plugin */
        $plugin = $modx->getObject('modPlugin', ['name' => 'MigxPageConfigurator']);
        if (!$plugin) {
            break;
        }
        $pluginId = (int)$plugin->get('id');

        $file = $modx->getOption('core_path') . 'components/migxpageconfigurator/elements/plugins/plugin.migxpageconfigurator.php';
        $code = is_file($file) ? trim((string)preg_replace('/\A\s*<\?php/', '', (string)file_get_contents($file))) : '';
        if ($code === '') {
            $modx->log(modX::LOG_LEVEL_ERROR, '[MPC] Код плагина не обновлён: не прочитан ' . $file);
        } elseif (!$plugin->get('static') && trim((string)$plugin->get('plugincode')) !== $code) {
            $plugin->set('plugincode', $code);
            if (!$plugin->save()) {
                $modx->log(modX::LOG_LEVEL_ERROR, '[MPC] Код плагина не обновлён: база не приняла запись');
            }
        }

        foreach ($requiredEvents as $eventName) {
            // Системное событие должно существовать — иначе привязка бессмысленна
            // (pdoToolsOnFenomInit/OnGetFormParams есть только при нужных пакетах).
            if (!$modx->getCount('modEvent', ['name' => $eventName])) {
                continue;
            }
            // Уже привязано — пропускаем (идемпотентность).
            if ($modx->getObject('modPluginEvent', ['pluginid' => $pluginId, 'event' => $eventName])) {
                continue;
            }
            /** @var modPluginEvent $pe */
            $pe = $modx->newObject('modPluginEvent');
            $pe->fromArray([
                'pluginid'    => $pluginId,
                'event'       => $eventName,
                'priority'    => 0,
                'propertyset' => 0,
            ], '', true, true);
            if ($pe->save()) {
                $modx->log(modX::LOG_LEVEL_INFO, "[MPC] Привязал плагин к событию '{$eventName}'");
            }
        }
        break;

    case xPDOTransport::ACTION_UNINSTALL:
        break;
}

return true;
