<?php

/**
 * Удаление пакета: сохранить файлы сайта из каталогов компонента и убрать объекты пакета.
 *
 * Стоит первым: пути берутся из настроек, а каталоги компонента ещё на месте.
 * После обновления xPDO считает объекты пакета существовавшими до него и не удаляет,
 * поэтому они убираются здесь. На классы пакета не опирается. Копия не удалась —
 * исключение: возврат false xPDO не останавливает, файлы были бы стёрты.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */

if ($options[xPDOTransport::PACKAGE_ACTION] !== xPDOTransport::ACTION_UNINSTALL) {
    return true;
}

(static function ($transport) {
    $modx   = $transport->xpdo;
    $ns     = 'migxpageconfigurator';
    $core   = MODX_CORE_PATH . 'components/' . $ns . '/';
    $assets = MODX_ASSETS_PATH . 'components/' . $ns . '/';
    $log    = static function ($text, $error = false) use ($modx) {
        // Обычный уровень журнала сайта — только ошибки, а окно админки пишет мимо файла.
        $level  = $modx->setLogLevel(xPDO::LOG_LEVEL_INFO);
        $target = $modx->getLogTarget();
        foreach ($target === 'FILE' ? [''] : ['', 'FILE'] as $to) {
            $modx->log($error ? xPDO::LOG_LEVEL_ERROR : xPDO::LOG_LEVEL_INFO, '[MIGXPageConfigurator] ' . $text, $to);
        }
        $modx->setLogLevel($level);
    };
    $tree = static function ($dir) {
        return new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    };

    // MODX при сохранении статического элемента меняет в файле пробелы и переводы строк.
    $hash = static function ($file) {
        return md5(trim(preg_replace('/\s+/', ' ', (string)file_get_contents($file))));
    };

    /* 1. Файлы сайта. */
    $shipped = [];
    foreach ($tree($transport->path . $transport->signature) as $file) {
        if (preg_match('#/\d+/(?:' . $ns . '/)?((?:elements|console)/.+|exclude_lexicons\.inc\.php)$#', str_replace('\\', '/', (string)$file), $m)) {
            $shipped[$m[1]] = $hash((string)$file);
        }
    }
    $sources = [
        'core/lexicon/' => $core . 'lexicon/', 'core/snapshots/' => $core . 'snapshots/', 'core/elements/' => $core . 'elements/',
        'core/console/manifests/' => $core . 'console/manifests/', 'assets/media/' => $assets . 'media/',
    ];
    foreach (['mpc_lexicon_path', 'mpc_manifests_path'] as $key) {
        $value = trim(str_replace('{core_path}', '', (string)$modx->getOption($key, null, '')));
        $dir   = $value === '' ? false : (realpath(MODX_CORE_PATH . ltrim($value, '/')) ?: realpath($value));
        $root  = realpath($core);
        if ($dir && $root && is_dir($dir) && strpos($dir . '/', $root . '/') === 0 && $dir !== $root) {
            $sources['core/' . substr($dir, strlen($root) + 1) . '/'] = $dir . '/';
        }
    }
    $copy = [];
    foreach ($sources as $to => $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        foreach ($tree($dir) as $file) {
            $rel  = $to . str_replace('\\', '/', substr((string)$file, strlen($dir)));
            $name = substr($rel, 5);
            $own  = strpos($rel, 'core/lexicon/') === 0 ? basename($rel) === 'default.inc.php'
                : isset($shipped[$name]) && $shipped[$name] === $hash((string)$file);
            if (!$own) {
                $copy[$rel] = (string)$file;
            }
        }
    }
    $exclude = 'exclude_lexicons.inc.php';
    if (is_file($core . $exclude) && (!isset($shipped[$exclude]) || $shipped[$exclude] !== $hash($core . $exclude))) {
        $copy['core/' . $exclude] = $core . $exclude;
    }
    if ($copy) {
        $backup = MODX_CORE_PATH . 'backup/' . $ns . '-' . date('Ymd-His') . '/';
        foreach ($copy as $rel => $file) {
            $dir = dirname($backup . $rel);
            if ((!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) || !@copy($file, $backup . $rel) || filesize($file) !== filesize($backup . $rel)) {
                $log('Удаление остановлено: не удалось сохранить файл сайта ' . $file . ' в ' . $backup . '. Проверьте права и место на диске и повторите удаление.', true);
                $modx->log(xPDO::LOG_LEVEL_INFO, 'COMPLETED');
                throw new RuntimeException('MIGXPageConfigurator: не удалось сохранить файлы сайта в ' . $backup);
            }
        }
        $log('Файлы сайта сохранены: ' . count($copy) . ' шт. в ' . $backup);
    } else {
        $log('Файлов сайта в каталогах пакета нет, сохранять нечего');
    }

    /* 2. Объекты пакета. */
    $remove = static function ($object, $label) use ($log) {
        $object->remove() ? $log('Удалено: ' . $label) : $log('Не удалось удалить: ' . $label, true);
    };
    $category = $modx->getObject('modCategory', ['category' => 'Migxpageconfigurator']);
    $home     = $category ? (int)$category->get('id') : 0;
    $isOurs   = static function ($element) use ($home, $ns) {
        return (int)$element->get('category') === $home || strpos((string)$element->get('static_file'), $ns . '/elements/') !== false;
    };
    $own = [
        'modPlugin'   => ['name', ['MigxPageConfigurator']],
        'modSnippet'  => ['name', ['getParsedConfigPath', 'getStaticSection', 'widgetHandler', 'mpcContacts', 'mpcThumb']],
        'modTemplate' => ['templatename', ['Пустой шаблон', 'Вывод содержимого']],
    ];
    foreach ($own as $class => list($field, $names)) {
        foreach ($modx->getCollection($class, [$field . ':IN' => $names]) as $element) {
            $label = $class . ' «' . $element->get($field) . '»';
            if (!$isOurs($element)) {
                $log('Оставлено, не из категории пакета: ' . $label);
                continue;
            }
            $id = (int)$element->get('id');
            if ($class === 'modTemplate') {
                $used = $modx->getCount('modResource', ['template' => $id]);
                if ($used || (int)$modx->getOption('default_template') === $id) {
                    // Без категории: иначе из-за своего же шаблона осталась бы категория пакета.
                    $modx->prepare('UPDATE ' . $modx->getTableName($class) . ' SET category = 0 WHERE id = ?')->execute([$id]);
                    $log('Оставлено: ' . $label . ' — ' . ($used ? 'используется ресурсами: ' . $used : 'шаблон сайта по умолчанию'));
                    continue;
                }
            }
            $remove($element, $label);
        }
    }

    /* Оставшийся статический элемент читал содержимое из каталога пакета — переносим его в базу. */
    $content = ['modTemplate' => 'content', 'modChunk' => 'snippet', 'modSnippet' => 'snippet', 'modPlugin' => 'plugincode', 'modTemplateVar' => 'default_text'];
    foreach ($content as $class => $field) {
        foreach ($modx->getCollection($class, ['static' => 1, 'static_file:LIKE' => '%' . $ns . '/elements/%']) as $element) {
            $file = $core . substr(strstr((string)$element->get('static_file'), $ns . '/elements/'), strlen($ns) + 1);
            $text = is_file($file) ? file_get_contents($file) : false;
            $sql  = 'UPDATE ' . $modx->getTableName($class) . ' SET static = 0' . ($text === false ? '' : ', ' . $field . ' = :text') . ' WHERE id = :id';
            $done = $modx->prepare($sql)->execute(['id' => $element->get('id')] + ($text === false ? [] : ['text' => $text]));
            $log(($done ? 'Содержимое перенесено в базу: ' : 'Не удалось перенести в базу: ') . $class . ' #' . $element->get('id'), !$done);
        }
    }

    foreach (['modEvent' => ['name', 'groupname', 'Migxpageconfigurator'], 'modMenu' => ['text', 'namespace', $ns],
        'modSystemSetting' => ['key', 'namespace', $ns], 'modNamespace' => ['name', 'name', $ns]] as $class => list($field, $by, $value)) {
        foreach ($modx->getCollection($class, [$by => $value]) as $object) {
            $remove($object, $class . ' ' . $object->get($field));
        }
    }

    if ($category) {
        // Поля TV остаются с данными сайта, но категорию пакета держать не должны.
        $modx->prepare('UPDATE ' . $modx->getTableName('modTemplateVar') . " SET category = 0 WHERE category = ? AND name IN ('mpc_config', 'contacts')")->execute([$home]);
        $foreign = $modx->getCount('modCategory', ['parent' => $home]);
        foreach (array_keys($content) as $class) {
            $foreign += $modx->getCount($class, ['category' => $home]);
        }
        $foreign ? $log('Оставлена категория Migxpageconfigurator: в ней элементы сайта, ' . $foreign . ' шт.') : $remove($category, 'категория Migxpageconfigurator');
    }

    /* 3. Ресурсы: класс пакета исчезнет, страницы должны остаться доступны. */
    $plain = class_exists('MODX\Revolution\modDocument') ? 'MODX\Revolution\modDocument' : 'modDocument';
    $set   = $modx->prepare('UPDATE ' . $modx->getTableName('modResource') . ' SET class_key = ? WHERE class_key IN (?, ?, ?, ?)');
    $done  = $set->execute([$plain, 'mpcType', 'mpcTypeCollection', 'Migxpageconfigurator\Model\mpcType', 'Migxpageconfigurator\Model\mpcTypeCollection']);
    $log($done ? 'Ресурсы типов страниц стали обычными документами: ' . $set->rowCount() : 'Не удалось изменить класс ресурсов типов страниц', !$done);

    /* 4. Файлы прежней версии, отложенные при обновлении, не должны вернуться на место. */
    foreach ($tree($transport->path . $transport->signature) as $file) {
        if (substr((string)$file, -14) === '.preserved.zip' && !@unlink((string)$file)) {
            $log('Не удалось удалить ' . $file, true);
        }
    }

    $log('Оставлены данные сайта: таблицы ' . $modx->getOption('table_prefix') . 'mpc_type и ' . $modx->getOption('table_prefix')
        . 'mpc_tracked_fields, поля TV и их значения, страница «Типы страниц» с дочерними, шаблон и страница «Контакты», источник файлов mpcMedia, '
        . 'конфигурации MIGX. Не нужны — удалите таблицы в базе, остальное в админке: Элементы, Ресурсы, Медиа → Источники файлов, MIGX.');
})($transport);

return true;
