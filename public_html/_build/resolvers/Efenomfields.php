<?php
/**
 * Резолвер: пишет в журнал установки поля сайта, Fenom в которых выводится текстом.
 *
 * Значения и настройку не меняет: исполнять ли Fenom из полей, решает владелец сайта.
 * Ошибка проверки установку не прерывает.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */
if (!$transport->xpdo || $options[xPDOTransport::PACKAGE_ACTION] === xPDOTransport::ACTION_UNINSTALL) {
    return true;
}
$modx = $transport->xpdo;

try {
    if (!class_exists('MpcServices\Handlers\FenomFieldScan', false)) {
        require_once $modx->getOption('core_path') . 'components/migxpageconfigurator/services/custom/Handlers/FenomFieldScan.php';
    }
    $allowed = (string)$modx->getOption('mpc_fenom_allowed_fields', null, '');
    $found   = (new \MpcServices\Handlers\FenomFieldScan($allowed))->scan($modx);
    foreach ($found as $name => $row) {
        $more = count($row['where']) - 5;
        $modx->log(modX::LOG_LEVEL_WARN, "[MPC] Fenom в поле «{$name}» выводится текстом: значений {$row['count']}, "
            . implode(', ', array_slice($row['where'], 0, 5)) . ($more > 0 ? " и ещё {$more}" : ''));
    }
    if ($found) {
        $modx->log(modX::LOG_LEVEL_WARN, '[MPC] Чтобы Fenom в этих полях исполнялся, задайте mpc_fenom_allowed_fields = '
            . trim($allowed . ',' . implode(',', array_keys($found)), ', ')
            . ' (только поля, которые заполняют доверенные менеджеры). Примеры значений: console/mpc fenom check');
    }
} catch (\Throwable $e) {
    $modx->log(modX::LOG_LEVEL_WARN, '[MPC] Поля с Fenom не проверены: ' . $e->getMessage() . ' Повторить: console/mpc fenom check');
}

return true;
