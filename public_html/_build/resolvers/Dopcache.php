<?php
/**
 * Резолвер: сбрасывает opcache для классов пакета.
 *
 * До opcache.revalidate_freq (при validate_timestamps=0 — до перезапуска PHP)
 * сервер отдаёт прежние классы вместе с новыми сниппетами из базы. Действует при
 * установке через админку: у CLI свой opcache.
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

return true;
