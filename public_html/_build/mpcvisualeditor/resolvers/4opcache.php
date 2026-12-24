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
    // Чужой путь в opcache.restrict_api запрещает сброс: сказать, что делать, а не сыпать предупреждениями PHP.
    $restrict = (string) ini_get('opcache.restrict_api');
    $script = isset($_SERVER['SCRIPT_FILENAME']) ? (string) $_SERVER['SCRIPT_FILENAME'] : '';
    if ($restrict !== '' && strpos($script, $restrict) !== 0) {
        if (!ini_get('opcache.validate_timestamps')) {
            $modx->log(modX::LOG_LEVEL_ERROR, '[mpcVisualEditor] Сброс opcache запрещён (opcache.restrict_api), '
                . 'а opcache.validate_timestamps=0: перезапустите PHP, иначе продолжит работать прежняя версия.');
        }
        return true;
    }
    $dirs = array(
        $modx->getOption('core_path') . 'components/mpcvisualeditor/',
        $modx->getOption('assets_path') . 'components/mpcvisualeditor/',
        // Темы лексикона MODX кэширует PHP-файлами по прежним путям.
        $modx->getCachePath() . 'lexicon_topics/',
    );
    foreach ($dirs as $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && strpos($file->getPathname(), '/mpcvisualeditor/') !== false) {
                opcache_invalidate($file->getPathname(), true);
            }
        }
    }
}

return true;
