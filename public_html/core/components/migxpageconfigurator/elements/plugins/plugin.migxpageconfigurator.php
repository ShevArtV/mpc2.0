<?php
/**
 * Общий плагин для всех системных событий.
 */

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 * @var \modX $modx
 * @var array $scriptProperties
 */

$autoload = $modx->getOption('core_path', null, MODX_CORE_PATH)
    . 'components/migxpageconfigurator/services/vendor/autoload.php';
if (!file_exists($autoload)) {
    return true;
}
require_once $autoload;
$className = 'MpcServices\\Plugins\\' . $modx->event->name;
if (class_exists($className)) {
    $pluginHandler = new $className($modx, $scriptProperties);
    $pluginHandler->run();
}