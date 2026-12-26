<?php
/** Дочерний процесс для previous.php: словарь поменяли — читается новый текст, а не байт-код прежнего. */

use MpcVEServices\Handlers\Support\CheckedAddress;
use MpcVEServices\Handlers\Support\CurrentValue;
use MpcVEServices\Handlers\Support\Dictionaries;
use MpcVEServices\Handlers\Support\WriteTarget;
use MpcVEServices\Mpcve;

require __DIR__ . '/stubs.php';
spl_autoload_register(static function ($class) {
    $components = __DIR__ . '/../../public_html/core/components/';
    foreach (['MpcVEServices\\' => 'mpcvisualeditor', 'MpcServices\\' => 'migxpageconfigurator'] as $prefix => $name) {
        $file = $components . $name . '/services/custom/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (strpos($class, $prefix) === 0 && is_file($file)) {
            require $file;
        }
    }
});
define('MODX_CORE_PATH', '/');
define('MODX_ASSETS_URL', '/');

if (!function_exists('opcache_get_status') || !opcache_get_status(false)) {
    exit('opcache выключен');
}
$dir = $argv[1];
$modx = new class ($dir) extends modX {
    private string $dir;

    public function __construct(string $dir)
    {
        parent::__construct([], []);
        $this->dir = $dir;
    }

    public function getOption($key, $options = null, $default = null)
    {
        return ['core_path' => $this->dir, 'mpc_lexicon_path' => 'lex/', 'cultureKey' => 'en',
            'mpc_arbitrary_lexicon_topics' => '77'][$key] ?? $default;
    }

    public function invokeEvent($name, $params = [])
    {
        return [];
    }

    public function log($level, $message)
    {
    }
};
$write = static function (string $text) use ($dir) {
    file_put_contents($dir . 'lex/en/77.inc.php', "<?php \$_lang = ['k' => '{$text}'];");
};
$read = static function () use ($dir): string {
    $_lang = [];
    include $dir . 'lex/en/77.inc.php';
    return $_lang['k'];
};
$write('первый');
$read();
$write('второй');
// Без сброса PHP отдаёт прежний текст — иначе проверка ничего не доказывает.
$stale = $read();
(new Dictionaries($modx))->forgetCompiled(['77', 'нет-такого']);
echo $stale, '/', $read();

// Ключ добавили в словарь: «было» находится и с темой, и без неё (тогда темы — из настройки).
$mpcve = new class ($modx) extends Mpcve {
    public function __construct(\modX $modx)
    {
        $this->logger = new \MpcVEServices\Logger($modx);
    }
};
foreach (['77', ''] as $topic) {
    file_put_contents($dir . 'lex/en/77.inc.php', "<?php \$_lang = [];");
    (new Dictionaries($modx))->forgetCompiled(['77']);
    include $dir . 'lex/en/77.inc.php';
    $write('третий');
    echo '/', (new CurrentValue($modx, $mpcve))->read(new CheckedAddress(
        ['type' => 'lexicon', 'resourceId' => 5, 'fieldName' => 'k', 'key' => 'k', 'topic' => $topic],
        new WriteTarget('resource', 5, false)
    )) ?? 'не найден';
}
