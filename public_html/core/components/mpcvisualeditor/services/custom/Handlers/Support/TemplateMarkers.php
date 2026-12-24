<?php

namespace MpcVEServices\Handlers\Support;

/**
 * Что автор сайта разметил для правки: имена TV, настройки и словари из атрибутов
 * data-mpc-* в исходных шаблонах. Источник — файлы элементов pdoTools и шаблоны с
 * чанками в БД: и то и другое редактору недоступно, поэтому разметке можно доверять,
 * в отличие от имён, присланных с запросом.
 */
class TemplateMarkers
{
    private const EXTENSIONS = ['.tpl', '.html'];

    private \modX $modx;

    /** @var array<string, string[]> имя атрибута → значения; общий на запрос */
    private static array $cache = [];

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /** @return string[] */
    public function tvNames(): array
    {
        return array_values(array_filter($this->values('data-mpc-tv'), [self::class, 'isStatic']));
    }

    /** @return string[] */
    public function settingKeys(): array
    {
        return array_values(array_filter($this->values('data-mpc-info'), [self::class, 'isStatic']));
    }

    /**
     * Словари из data-mpc-lexicon="topic:key". Ключ может собираться на лету, но словарь
     * обязан быть назван явно; словари страниц (числовые) так не адресуются.
     *
     * @return string[]
     */
    public function lexiconTopics(): array
    {
        $topics = [];
        foreach ($this->values('data-mpc-lexicon') as $value) {
            $pos = strpos($value, ':');
            $topic = $pos === false ? '' : trim(substr($value, 0, $pos));
            if ($topic !== '' && self::isStatic($topic) && !ctype_digit($topic)) {
                $topics[$topic] = true;
            }
        }
        return array_map('strval', array_keys($topics));
    }

    /** Значение без выражений Fenom и тегов MODX. */
    private static function isStatic(string $value): bool
    {
        return $value !== '' && strpbrk($value, '{}$[]<>') === false;
    }

    /** @return string[] */
    private function values(string $attribute): array
    {
        if (!isset(self::$cache[$attribute])) {
            $found = [];
            $pattern = '/\s' . preg_quote($attribute, '/') . '\s*=\s*(["\'])(.*?)\1/s';
            foreach ($this->sources($attribute) as $html) {
                if (preg_match_all($pattern, $html, $m)) {
                    foreach ($m[2] as $value) {
                        $found[trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'))] = true;
                    }
                }
            }
            self::$cache[$attribute] = array_map('strval', array_keys($found));
        }
        return self::$cache[$attribute];
    }

    /** Тексты шаблонов, где встречается атрибут. */
    private function sources(string $attribute): iterable
    {
        foreach ($this->files() as $file) {
            $html = (string)@file_get_contents($file);
            if (strpos($html, $attribute) !== false) {
                yield $html;
            }
        }
        foreach (['modTemplate' => 'content', 'modChunk' => 'snippet'] as $class => $column) {
            $stmt = $this->modx->prepare(
                "SELECT `{$column}` FROM " . $this->modx->getTableName($class) . " WHERE `{$column}` LIKE ?"
            );
            if ($stmt && $stmt->execute(['%' . $attribute . '%'])) {
                foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $html) {
                    yield (string)$html;
                }
            }
        }
    }

    private function files(): iterable
    {
        $dir = $this->elementsDir();
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $extensions = array_filter(array_merge(
            self::EXTENSIONS,
            [(string)$this->modx->getOption('mpc_tpl_file_extension', null, '.tpl')]
        ));
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($it as $file) {
                foreach ($extensions as $ext) {
                    if ($file->isFile() && substr($file->getFilename(), -strlen($ext)) === $ext) {
                        yield $file->getPathname();
                        break;
                    }
                }
            }
        } catch (\UnexpectedValueException $e) {
            $this->modx->log(\modX::LOG_LEVEL_ERROR, '[mpcVE] каталог шаблонов не читается: ' . $e->getMessage());
        }
    }

    private function elementsDir(): string
    {
        $core = (string)$this->modx->getOption('core_path', null, MODX_CORE_PATH);
        $dir = (string)$this->modx->getOption('pdotools_elements_path', null, '{core_path}elements/');
        $dir = str_replace(
            ['{core_path}', '{base_path}', '{assets_path}'],
            [$core, (string)$this->modx->getOption('base_path'), (string)$this->modx->getOption('assets_path')],
            $dir
        );
        return rtrim(str_replace('//', '/', $dir), '/');
    }
}
