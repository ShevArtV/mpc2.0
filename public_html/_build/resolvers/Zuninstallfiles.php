<?php

/**
 * Удаление пакета: остатки каталогов компонента. Файлы сайта к этому шагу уже
 * сохранены (0auninstall.php), файловые резолверы стёрли только состав архива.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */

if ($options[xPDOTransport::PACKAGE_ACTION] === xPDOTransport::ACTION_UNINSTALL) {
    foreach ([MODX_CORE_PATH, MODX_ASSETS_PATH] as $root) {
        $dir = $root . 'components/migxpageconfigurator/';
        if (is_dir($dir)) {
            $transport->xpdo->getCacheManager()->deleteTree($dir, ['deleteTop' => true, 'skipDirs' => false, 'extensions' => []]);
            clearstatcache();
            $gone = !is_dir($dir);
            $transport->xpdo->log($gone ? xPDO::LOG_LEVEL_INFO : xPDO::LOG_LEVEL_ERROR, '[MPC] ' . ($gone ? 'Удалён каталог ' : 'Не удалось удалить каталог ') . $dir);
        }
    }
}

return true;
