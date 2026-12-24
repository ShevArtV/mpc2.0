<?php
/**
 * Resolver: удалить файлы, которые прошлые версии ставили на сайт по ошибке
 * сборки. Обновление пакета лишние файлы само не убирает.
 *
 * Удаляются только файлы из этого списка; выгрузки, созданные на сайте,
 * остаются — о них пишется строка в лог.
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
        $core   = MODX_CORE_PATH . 'components/migxpageconfigurator/';
        $assets = MODX_ASSETS_PATH . 'components/migxpageconfigurator/';
        $export = $assets . 'lexicons-export/';

        $files = [
            $core . 'services/composer.json',
            $core . 'services/composer.lock',
            $assets . 'js/mgr/widgets.js',
            $export . 'page-types_lexicons.xlsx',
            $export . 'tpl-shablon-primer_lexicons.xlsx',
        ];
        foreach (['000330', '000426', '001027', '001041', '001707', '001817', '002319',
                  '002955', '003156', '003409', '005401'] as $time) {
            $files[] = $export . 'lexicons_all-in-one_2026-06-07_' . $time . '.xlsx';
        }
        foreach ($files as $file) {
            if (is_file($file) && !@unlink($file)) {
                $modx->log(modX::LOG_LEVEL_WARN, 'Не удалось удалить лишний файл: ' . $file);
            }
        }

        if (is_dir($export)) {
            $left = array_diff(scandir($export) ?: [], ['.', '..']);
            if (!$left) {
                @rmdir($export);
            } else {
                $modx->log(modX::LOG_LEVEL_WARN, 'В каталоге ' . $export . ' остались старые выгрузки словарей ('
                    . count($left) . '), они доступны по прямой ссылке. Удалите их, если они не нужны.');
            }
        }
        break;

    case xPDOTransport::ACTION_UNINSTALL:
        break;
}

return true;
