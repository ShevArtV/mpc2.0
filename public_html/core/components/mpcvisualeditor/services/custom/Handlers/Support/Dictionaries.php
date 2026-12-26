<?php

namespace MpcVEServices\Handlers\Support;

use MpcServices\Handlers\LexiconWriter;
use MpcServices\Handlers\Support\Culture;

/** Файлы словарей текущего языка: чтение в обход устаревшего байт-кода. */
class Dictionaries
{
    private \modX $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    public function culture(): string
    {
        return (string)Culture::resolve($this->modx);
    }

    /** Все тексты одного файла: ключ => текст. */
    public function texts(string $name): array
    {
        $this->forgetCompiled([$name]);
        return $this->writer()->all($name);
    }

    /** Словарь страницы; у страницы статичных блоков это page-types. */
    public function textsOfPage(int $pageId): array
    {
        return $this->texts($this->writer()->identifier($pageId));
    }

    public function path(): string
    {
        return $this->modx->getOption('core_path', null, MODX_CORE_PATH)
            . $this->modx->getOption('mpc_lexicon_path', null, 'components/migxpageconfigurator/lexicon/');
    }

    /**
     * Словарь — PHP-файл, и opcache ещё пару секунд после правки отдаёт прежний текст.
     * При правках подряд в журнал попало бы устаревшее значение.
     *
     * @param string[] $names
     */
    public function forgetCompiled(array $names): void
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }
        $dir = rtrim($this->path(), '/') . '/' . basename($this->culture()) . '/';
        foreach ($names as $name) {
            $file = $dir . basename((string)$name) . '.inc.php';
            if (is_file($file)) {
                @opcache_invalidate($file, true);
            }
        }
    }

    private function writer(): LexiconWriter
    {
        return new LexiconWriter($this->modx, [
            'culture'              => $this->culture(),
            'corePath'             => (string)$this->modx->getOption('core_path', null, MODX_CORE_PATH),
            'lexiconPath'          => (string)$this->modx->getOption(
                'mpc_lexicon_path',
                null,
                'components/migxpageconfigurator/lexicon/'
            ),
            'lexiconFilenameField' => (string)$this->modx->getOption('mpc_lexicon_filename_field', null, 'id'),
            'allowedTags'          => explode(',', (string)$this->modx->getOption('mpc_allowed_tags', null, '')),
            'allowModxTags'        => (bool)$this->modx->getOption('mpc_allow_modx_tags', null, false),
        ]);
    }
}
