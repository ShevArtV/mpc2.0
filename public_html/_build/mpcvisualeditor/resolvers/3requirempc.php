<?php
/**
 * Resolver: проверка версии migxpageconfigurator — через него редактор читает и пишет.
 *
 * Установку НЕ блокируем: пакеты нередко ставят парой, и порядок в менеджере пакетов не
 * гарантирован — обновление mpc следом само чинит ситуацию. Задача резолвера — чтобы
 * причина была в журнале установки, а не искалась по трассировке.
 *
 * @var xPDOTransport $transport
 * @var array $options
 * @var modX $modx
 */

if (!$transport->xpdo || $options[xPDOTransport::PACKAGE_ACTION] === xPDOTransport::ACTION_UNINSTALL) {
    return true;
}

$modx =& $transport->xpdo;
$required = '2.6.11';

$q = $modx->newQuery('transport.modTransportPackage');
$q->where(array('signature:LIKE' => 'migxpageconfigurator-%', 'installed:IS NOT' => null));
$q->sortby('installed', 'DESC');
$q->limit(1);
$package = $modx->getObject('transport.modTransportPackage', $q);
// Версию берём из подписи: отдельные поля версии заполнены не у каждого способа установки.
$installed = $package && preg_match('/-(\d+\.\d+\.\d+)/', $package->get('signature'), $m) ? $m[1] : '';

if ($installed === '' || version_compare($installed, $required, '<')) {
    $modx->log(
        modX::LOG_LEVEL_ERROR,
        "[mpcVisualEditor] Нужен migxpageconfigurator {$required} или новее, сейчас "
        . ($installed === '' ? 'не установлен' : "стоит {$installed}")
        . '. Обновите его: до этого правка страниц на сайте может не работать.'
    );
}

return true;
