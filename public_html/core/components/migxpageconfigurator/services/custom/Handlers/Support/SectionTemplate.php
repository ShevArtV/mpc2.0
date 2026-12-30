<?php

namespace MpcServices\Handlers\Support;

/**
 * Как нарезанный шаблон секции выводит поле: через словарь или как есть. По схеме этого
 * не узнать: адрес ссылки — такое же текстовое поле, как заголовок.
 */
class SectionTemplate
{
    private string $html;

    public function __construct(\modX $modx, array $section)
    {
        $this->html = (string)$this->read($modx, $section);
    }

    /** @return bool|null null — шаблон поле не выводит */
    public function throughLexicon(string $field, int $depth): ?bool
    {
        // Элементы таблицы нарезка называет $item1, $item2 — по глубине.
        $name = preg_quote('$' . ($depth ? 'item' . $depth . '.' : '') . $field, '~') . '(?![\w.\[])';
        if (preg_match('~\'\{' . $name . '\}\'[^{}]*\|\s*lexicon|(?:\#\#|\{|\()\s*' . $name . '\s*\|(?:[^{}]*\|)?\s*lexicon~u', $this->html)) {
            return true;
        }
        // Вывод как есть и значение списка: у списка в словаре лежит подпись, а не само значение.
        return preg_match('~(?:\#\#|\{|\~|=)\s*' . $name . '\s*[|}]~u', $this->html) ? false : null;
    }

    private function read(\modX $modx, array $section): ?string
    {
        $root = (string)$modx->getOption('pdotools_elements_path', null, '');
        $root = str_replace(
            ['{core_path}', '{base_path}', '{assets_path}'],
            [$modx->getOption('core_path', null, ''), $modx->getOption('base_path', null, ''), $modx->getOption('assets_path', null, '')],
            $root
        );
        $file = str_replace('\\', '/', trim((string)($section['file_name'] ?? '')));
        if ($file === '') {
            $file = $modx->getOption('mpc_path_to_sections', null, 'sections/')
                . strtolower((string)($section['MIGX_formname'] ?? ''))
                . $modx->getOption('mpc_tpl_file_extension', null, '.tpl');
        } elseif ($root !== '' && strpos($file, $root) === 0) {
            $file = substr($file, strlen($root));
        }
        $path = $root . ltrim($file, '/');
        return $root !== '' && is_file($path) ? (string)file_get_contents($path) : null;
    }
}
