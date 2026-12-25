<?php
/*
/usr/local/php/php-7.4/bin/php -d display_errors -d error_reporting=E_ALL ~/art-sites.ru/htdocs/mpc-app/_build/build.php
/usr/local/php/php-7.4/bin/php ~/art-sites.ru/htdocs/mpc-app/_build/build.php
*/
if (!defined('MODX_CORE_PATH')) {
    $path = dirname(__FILE__);
    while (!file_exists($path . '/core/config/config.inc.php') && (strlen($path) > 1)) {
        $path = dirname($path);
    }
    define('MODX_CORE_PATH', $path . '/core/');
}
if (!defined('PKG_NAME')) {
    define('PKG_NAME', 'MigxPageConfigurator');
}
return [
    'name' => 'MigxPageConfigurator',
    'name_lower' => 'migxpageconfigurator',
    'version' => '2.6.18',
    'release' => 'pl',
    // Install package to site right after build
    'install' => false,
    // Which elements should be updated on package upgrade
    'update' => [
        'chunks' => false,
        // true с 2.5.68-rc: иначе гейт permissions=mpc_view у пункта меню
        // не доедет до сайтов, где пакет уже стоит (пункт обновляется по text).
        'menus' => true,
        'permission' => false,
        // false: выключенность плагина и приоритеты событий сайта сохраняет 9bindevents.php
        'plugins' => false,
        'policies' => false,
        'policy_templates' => false,
        // false: иначе при удалении пакета xPDO сотрёт «Типы страниц» вместе с дочерними
        'resources' => false,
        'settings' => false,
        'snippets' => true,
        // false: занятые шаблоны при удалении остаются, решает 0auninstall.php
        'templates' => false,
        'widgets' => false,
    ],
    // Which elements should be static by default
    'static' => [
        'plugins' => false,
        'snippets' => false,
        'chunks' => false,
    ],
    // Log settings
    'log_level' => !empty($_REQUEST['download']) ? 0 : 3,
    'log_target' => php_sapi_name() == 'cli' ? 'ECHO' : 'HTML',
    // Download transport.zip after build
    'download' => !empty($_REQUEST['download']),
];
