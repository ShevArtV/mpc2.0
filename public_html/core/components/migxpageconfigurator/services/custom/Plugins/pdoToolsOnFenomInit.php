<?php
/**
 * Сервис для обработки события pdoToolsOnFenomInit
 * Для добавления нового модификатора необходимо добавить его в массив $modifiers и создать новый приватный метод с таким же именем.
 */

namespace MpcServices\Plugins;

use MpcServices\Handlers\FenomDataGuard;
use MpcServices\Mpc;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class pdoToolsOnFenomInit extends PluginHandler
{
    /**
     * @var \Fenom $fenom
     */
    private \Fenom $fenom;

    private array $modifiers = [
        'version',
        'include',
        'lexicon',
        'reslexicons',
        'lexiconsarr',
    ];

    /**
     * Модификаторы, после которых в значении могут появиться новые символы разметки:
     * их результат в шаблоне секции защищается так же, как само значение.
     */
    private const DECODERS = [
        'urldecode', 'rawurldecode', 'base64_decode', 'html_entity_decode', 'htmlspecialchars_decode', 'unescape',
        'json_decode', 'fromJSON', 'limit', 'ellipsis', 'hex2bin', 'stripcslashes', 'quoted_printable_decode',
        'convert_uudecode', 'unserialize', 'lexicon', 'lexiconsarr',
    ];

    public function run()
    {
        if (!$this->fenom = $this->scriptProperties['fenom']) {
            return;
        }
        $this->addModifiers();
        $this->guardDecoders();

    }

    private function addModifiers()
    {
        if (!empty($this->modifiers)) {
            foreach ($this->modifiers as $modifier) {
                if (method_exists($this, $modifier)) {
                    $this->fenom->addModifier($modifier, function (...$args) use ($modifier) {
                        return $this->$modifier($args);
                    });
                }
            }
        }
    }

    private function guardDecoders(): void
    {
        foreach (self::DECODERS as $name) {
            // Не зарегистрированный или запрещённый настройками модификатор так и остаётся недоступным.
            $original = $this->fenom->getModifier($name);
            if (is_callable($original)) {
                $this->fenom->addModifier($name, static function (...$args) use ($original) {
                    return FenomDataGuard::decoded($original(...$args));
                });
            }
        }
    }

    private function lexicon($args)
    {
        // Два порядка аргументов: (ключ, язык, параметры) — наш, (ключ, параметры, язык) — pdoTools,
        // им пользуются чанки miniShop2. Параметры — всегда массив, по нему и различаем.
        $key = $args[0];
        [$language, $params] = is_array($args[1] ?? null)
            ? [$args[2] ?? null, $args[1]]
            : [$args[1] ?? null, $args[2] ?? []];
        $result = $this->modx->lexicon($key, $params, $language ?? $this->modx->getOption('cultureKey'));
        if($result === $key){
            return '';
        }
        return $result;
    }

    private function reslexicons($args)
    {
        $id = $args[0];
        $template = $args[1];
        // Request-scoped singleton: модификатор зовётся per-resource (десятки раз
        // на каталоге), а конструктор Mpc дорогой. См. Mpc::instance().
        Mpc::instance($this->modx)->loadLexicons($id, $template);
    }

    private function lexiconsarr($args)
    {
        $id = $args[0];
        $template = $args[1];
        return Mpc::instance($this->modx)->getResourceLexicons($id, $template);
    }

    private function version($args)
    {
        $path = $args[0];
        $dir = $args[1] ?? 'basePath';
        // whitelist свойства: иначе $this->$dir дал бы доступ к любому свойству
        // (modx, scriptProperties, …) через аргумент Fenom.
        if (!in_array($dir, ['basePath', 'corePath'], true)) {
            $dir = 'basePath';
        }
        $filepath = ($this->$dir ?? '') . rtrim(trim($path), '/');
        if (file_exists($filepath)) {
            $path .= '?v=' . date('dmYHis', filemtime($filepath));
        }
        return $path;
    }

    private function include($args)
    {
        // Граница — каталоги с элементами, а не весь core: там лежит и конфигурация.
        $real = realpath(rtrim($this->corePath, '/') . '/' . ltrim((string)$args[0], '/'));
        if ($real === false || !is_file($real)) {
            return '';
        }
        foreach ($this->includeDirs() as $dir) {
            if (strpos($real, $dir . DIRECTORY_SEPARATOR) === 0) {
                return str_replace('##', '{', (string)file_get_contents($real));
            }
        }
        return '';
    }

    /** @return string[] разрешённые каталоги модификатора include (настройка mpc_include_paths) */
    private function includeDirs(): array
    {
        $dirs = [(string)$this->modx->getOption('pdotools_elements_path', null, '')];
        $raw  = (string)$this->modx->getOption('mpc_include_paths', null, '');
        foreach (explode(',', $raw) as $dir) {
            $dirs[] = trim($dir);
        }
        $result = [];
        foreach ($dirs as $dir) {
            $dir = str_replace(['{core_path}', '{base_path}'], [$this->corePath, MODX_BASE_PATH], $dir);
            if ($dir === '') {
                continue;
            }
            $real = realpath($dir[0] === '/' ? $dir : rtrim($this->corePath, '/') . '/' . $dir);
            // Сам core и всё, что его содержит, каталогом элементов быть не может.
            if ($real !== false && strpos(realpath($this->corePath) . '/', rtrim($real, '/') . '/') !== 0) {
                $result[] = rtrim($real, '/');
            }
        }
        return $result;
    }
}
