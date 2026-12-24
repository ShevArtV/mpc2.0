<?php
/**
 * Resolver: создаёт таблицу модели mpcVE (mpcve_changelog для mpcveChangeLog).
 *
 * Нужно и на INSTALL, и на UPGRADE: до появления модели таблица создавалась
 * лениво в рантайме (Handlers/ChangeLog, raw PDO). createObjectContainer
 * идемпотентен — существующую таблицу с данными не трогает. При удалении пакета
 * таблица удаляется вместе с журналом.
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
        $modx->addPackage('mpcvisualeditor', MODX_CORE_PATH . 'components/mpcvisualeditor/model/');
        $manager = $modx->getManager();
        $manager->createObjectContainer('mpcveChangeLog');
        $modx->log(modX::LOG_LEVEL_INFO, '[mpcVE] Контейнер mpcveChangeLog (таблица mpcve_changelog) создан/проверен');
        break;

    case xPDOTransport::ACTION_UNINSTALL:
        // Имя — из префикса: файлов модели на этом шаге уже может не быть.
        $table = $modx->escape($modx->getOption(xPDO::OPT_TABLE_PREFIX) . 'mpcve_changelog');
        if ($modx->exec("DROP TABLE IF EXISTS {$table}") === false) {
            $modx->log(modX::LOG_LEVEL_ERROR, '[mpcVE] Не удалось удалить таблицу журнала правок');
        }
        break;
}

return true;
