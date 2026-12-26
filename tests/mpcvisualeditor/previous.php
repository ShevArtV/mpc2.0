<?php
/** Прежнее значение для журнала и отката: ключ словаря вместо текста не годится. Подключается из run.php. */

use MpcVEServices\Handlers\Support\CheckedAddress;
use MpcVEServices\Handlers\Support\CurrentValue;
use MpcVEServices\Handlers\Support\WriteTarget;
use MpcVEServices\Mpcve;

spl_autoload_register(static function ($class) {
    $file = __DIR__ . '/../../public_html/core/components/migxpageconfigurator/services/custom/'
        . str_replace('\\', '/', substr($class, 12)) . '.php';
    if (strpos($class, 'MpcServices\\') === 0 && is_file($file)) {
        require $file;
    }
});

defined('MODX_CORE_PATH') || define('MODX_CORE_PATH', '/');
defined('MODX_ASSETS_URL') || define('MODX_ASSETS_URL', '/');

// 1 — статичные блоки (page-types), 2 — тип, 5 — страница.
$dir = sys_get_temp_dir() . '/mpcve-previous-' . getmypid() . '/';
mkdir($dir . 'lex/en', 0700, true);
$dictionary = static function (int $id, array $texts) use ($dir) {
    file_put_contents($dir . "lex/en/{$id}.inc.php", '<?php $_lang = ' . var_export($texts, true) . ';');
};

$core = static function (array $config, array $options = []) use ($dir): array {
    $modx = new class ($options + ['core_path' => $dir, 'mpc_lexicon_path' => 'lex/', 'mpc_use_lexicons' => 1,
        'cultureKey' => 'en', 'mpc_set_language_on_request' => 0]) extends \modX {
        private array $options;

        public function __construct(array $options)
        {
            parent::__construct(['web' => ['load', 'view', 'save'], 'mgr' => []], []);
            $this->options = $options;
        }

        public function getOption($key, $options = null, $default = null)
        {
            $value = $this->options[$key] ?? $default;
            if ($value instanceof \Throwable) {
                throw $value;
            }
            return $value;
        }

        public function lexicon($key, $params = [])
        {
            return $key;
        }

        public function invokeEvent($name, $params = [])
        {
            return [];
        }

        public function log($level, $message)
        {
        }

        public function getObject($class, $id = null)
        {
            return new class ('text') extends \modTemplateVar {
                public function get($field)
                {
                    return ['pagetitle' => 'mpc_resource_pagetitle', 'longtitle' => 'Обычный заголовок',
                        'introtext' => 'mpc_resource_introtext'][$field] ?? '';
                }

                public function getValue($id)
                {
                    return 'mpc_resource_tv_promo';
                }
            };
        }

        public function prepare($sql)
        {
            return new class (strpos($sql, 'JOIN') !== false) {
                private bool $type;

                public function __construct(bool $type)
                {
                    $this->type = $type;
                }

                public function execute($params)
                {
                    return true;
                }

                public function fetchColumn()
                {
                    return 'web';
                }

                public function fetchAll($mode)
                {
                    return $this->type ? [2] : [];
                }
            };
        }
    };
    $mpcve = new class ($modx, $config) extends Mpcve {
        public ?string $written = null;
        private array $sections;
        private \modX $core;

        public function __construct(\modX $modx, array $sections)
        {
            $this->core = $modx;
            $this->logger = new \MpcVEServices\Logger($modx);
            $this->sections = $sections;
        }

        public function readConfig(string $level, int $resourceId): array
        {
            return ['success' => true, 'data' => ['config' => $this->sections]];
        }

        public function writeField(array $address, $value): array
        {
            $this->written = $value;
            return ['success' => true];
        }

        public function readLexicons(string $level, int $resourceId): array
        {
            $file = $this->core->getOption('core_path') . 'lex/en/'
                . ['global' => 1, 'type' => 2, 'resource' => $resourceId][$level] . '.inc.php';
            $_lang = [];
            if ($this->core->getOption('mpc_use_lexicons') && is_file($file)) {
                include $file;
            }
            return $_lang;
        }
    };
    return [$modx, $mpcve];
};
$previous = static function (array $config, array $options = []) use ($core): CurrentValue {
    return new CurrentValue(...$core($config, $options));
};
$at = static function (string $field, array $more = [], string $level = 'resource'): CheckedAddress {
    return new CheckedAddress(
        $more + ['type' => 'field', 'resourceId' => 5, 'section' => 'hero', 'fieldName' => $field, 'level' => $level],
        new WriteTarget($level, ['global' => 1, 'type' => 2, 'resource' => 5][$level], $level !== 'resource')
    );
};
$hero = static function (array $fields): array {
    return [['MIGX_formname' => 'hero', 'section_name' => 'hero', 'lexicon_prefix' => 'hero'] + $fields];
};

$dictionary(1, ['hero_title' => 'Общий', 'hero_text' => 'Текст page-types', 'hero_list_1_name_1' => 'Строка', 'hero_photo_alt' => 'Подпись']);
$dictionary(2, ['hero_title' => 'Типовой', 'hero_sub' => 'Подзаголовок типа']);
$dictionary(5, ['hero_title' => 'Свой', 'hero_text' => 'hero_text', 'mpc_resource_pagetitle' => 'Страница']);
$fields = ['title' => 'hero_title', 'text' => 'hero_text', 'sub' => 'hero_sub', 'lost' => 'hero_lost', 'plain' => 'Просто текст',
    'color' => 'dark_blue', 'list' => '[{"MIGX_id":"1","name":"hero_list_1_name_1","class":"big_box"}]',
    'photo' => '[{"src":"img/hero_photo.jpg","alt":"hero_photo_alt"}]', 'bad' => '[{"src":"hero_bad","alt":""}]',
    'rows' => '[{"MIGX_id":"1","name":"hero_rows_1_name"}]', 'count' => 5, 'object' => '{"name":"hero_list_1_name_1"}'];
$now = $previous($hero($fields));

$check('прежнее: свой словарь важнее общих', $now->read($at('title')) === 'Свой');
$check('прежнее: словарь типа', $now->read($at('sub')) === 'Подзаголовок типа');
$check('прежнее: page-types; ключ вместо текста в своём словаре пропущен', $now->read($at('text')) === 'Текст page-types');
$check('прежнее: на уровне типа словарь страницы не виден', $now->read($at('title', [], 'type')) === 'Типовой');
$check('прежнее: на общем уровне только page-types', $now->read($at('title', [], 'global')) === 'Общий');
$check('прежнее: ключ без текста — не откатывается', $now->read($at('lost')) === null);
$check('прежнее: файл картинки без текста — не откатывается', $now->read($at('bad')) === null);
$check('прежнее: обычный текст', $now->read($at('plain')) === 'Просто текст');
$check('прежнее: код с подчёркиванием — не ключ', $now->read($at('color')) === 'dark_blue');
$check('прежнее: поля ещё нет', $now->read($at('new')) === '');
$check('прежнее: список', $now->read($at('list')) === '[{"MIGX_id":"1","name":"Строка","class":"big_box"}]');
$check('прежнее: в строке списка ключ без текста', $now->read($at('rows')) === null);
$check('прежнее: число', $now->read($at('count')) === '5');
$check('прежнее: запись вместо списка', $now->read($at('object')) === '{"name":"Строка"}');
$check('прежнее: картинка', json_decode((string)$now->read($at('photo')), true) === [['src' => 'img/hero_photo.jpg', 'alt' => 'Подпись']]);
$check('прежнее: поле страницы', $now->read($at('pagetitle', ['type' => 'rfield'])) === 'Страница');
$check('прежнее: поле страницы, ключ без текста', $now->read($at('introtext', ['type' => 'rfield'])) === null);
$check('прежнее: поле страницы без словаря', $now->read($at('longtitle', ['type' => 'rfield'])) === 'Обычный заголовок');
$check('прежнее: TV без текста — не откатывается', $now->read($at('promo', ['type' => 'tv'])) === null);
$check('прежнее: лексиконы выключены', $previous($hero($fields), ['mpc_use_lexicons' => 0])->read($at('title')) === 'hero_title');

if (method_exists($now, 'restorable')) {
    $check('откат: обычный текст без изменений', $now->restorable($at('title'), 'Было') === 'Было');
    $check('откат: пустое значение', $now->restorable($at('title'), '') === '');
    $check('откат: ключ старой записи — унаследованный текст, а не нынешний', $now->restorable($at('title'), 'hero_title') === 'Типовой');
    $check('откат: ключ старой записи из page-types', $now->restorable($at('text'), 'hero_text') === 'Текст page-types');
    $check('откат: ключ без текста', $now->restorable($at('lost'), 'hero_lost') === null);
    $check('откат: на общем уровне унаследовать не от кого', $now->restorable($at('title', [], 'global'), 'hero_title') === null);
    $check('откат: ключ внутри списка', $now->restorable($at('list'), $fields['list']) === '[{"MIGX_id":"1","name":"Строка","class":"big_box"}]');
    $check('откат: список без ключей байт в байт', $now->restorable($at('list'), '[ {"name":"a"} ]') === '[ {"name":"a"} ]');
    $check('откат: ключ картинки в строке списка',
        $now->restorable($at('img', ['parentField' => 'cards', 'idx' => 1]), '[{"src":"hero_cards_1"}]') === null);
    $check('откат: словарь отдаётся как есть', $now->restorable($at('some_key', ['type' => 'lexicon']), 'x_some_key') === 'x_some_key');
    $check('откат: лексиконы выключены', $previous([], ['mpc_use_lexicons' => 0])->restorable($at('title'), 'hero_title') === 'hero_title');
    $check('откат: словари не прочитаны — отказ',
        $previous([], ['mpc_use_lexicons' => new \RuntimeException('нет базы')])->restorable($at('title'), 'hero_title') === null);
} else {
    $check('откат старых записей', false);
}

$seen = (string)shell_exec(PHP_BINARY . ' -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.revalidate_freq=600'
    . ' -d opcache.file_update_protection=0 ' . escapeshellarg(__DIR__ . '/opcache.php') . ' ' . escapeshellarg($dir) . ' 2>&1');
$check('словарь после правки: не байт-код прежнего (' . $seen . ')', in_array($seen, ['первый/второй/третий/третий', 'opcache выключен'], true));

require __DIR__ . '/revert.php';

array_map('unlink', glob($dir . 'lex/en/*'));
array_map('rmdir', [$dir . 'lex/en', $dir . 'lex', $dir]);
