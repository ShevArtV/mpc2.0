<?php
/**
 * Resolver: сбрасывает opcache для файлов пакета.
 *
 * Иначе до opcache.revalidate_freq (при validate_timestamps=0 — до перезапуска PHP) сервер
 * смешивает прежние классы с новыми. Действует при установке через админку: у CLI opcache свой.
 *
 * @var xPDOTransport $transport
 * @var array $options
 * @var modX $modx
 */
if ($transport->xpdo && function_exists('opcache_invalidate')
    && $options[xPDOTransport::PACKAGE_ACTION] !== xPDOTransport::ACTION_UNINSTALL) {
    $modx =& $transport->xpdo;
    foreach (array('core_path', 'assets_path') as $root) {
        $dir = $modx->getOption($root) . 'components/mpcvisualeditor/';
        if (!is_dir($dir)) {
            continue;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                @opcache_invalidate($file->getPathname(), true);
            }
        }
    }
}

return true;
