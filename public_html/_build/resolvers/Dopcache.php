<?php
/**
 * Резолвер: сбрасывает opcache для классов пакета и собранные шаблоны pdoTools.
 *
 * До opcache.revalidate_freq (при validate_timestamps=0 — до перезапуска PHP)
 * сервер отдаёт прежние классы вместе с новыми сниппетами из базы. Действует при
 * установке через админку: у CLI свой opcache. Шаблоны pdoTools собраны с модификаторами
 * прежней версии пакета и сами не пересобираются, пока не изменится их текст.
 *
 * @var xPDOTransport $transport
 * @var array $options
 * @var modX $modx
 */
if ($transport->xpdo && function_exists('opcache_invalidate')
    && $options[xPDOTransport::PACKAGE_ACTION] !== xPDOTransport::ACTION_UNINSTALL) {
    $modx =& $transport->xpdo;
    $base = $modx->getOption('core_path') . 'components/migxpageconfigurator/';
    foreach (['services/custom', 'services/vendor/composer', 'elements', 'processors', 'controllers'] as $dir) {
        if (!is_dir($base . $dir)) {
            continue;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . $dir, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                @opcache_invalidate($file->getPathname(), true);
            }
        }
    }
}

if ($options[xPDOTransport::PACKAGE_ACTION] !== xPDOTransport::ACTION_UNINSTALL) {
    $core = $transport->xpdo->getOption('core_path');
    $own  = str_replace('{core_path}', $core, (string)$transport->xpdo->getOption('pdotools_cache_path', null, ''));
    foreach (array_unique(array_filter([rtrim($own, '/'), $core . 'cache/pdotools', $core . 'cache/default/pdotools'])) as $dir) {
        foreach (glob($dir . '/file/*.php') ?: [] as $file) {
            @unlink($file);
        }
    }
    $transport->xpdo->getCacheManager()->refresh(['default' => []]);
}

return true;
