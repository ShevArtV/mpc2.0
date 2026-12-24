<?php

namespace MpcVEServices\Handlers\Support;

/**
 * Словари, в которые разрешено писать по адресу «topic:key»: перечислены в
 * mpc_arbitrary_lexicon_topics или названы в разметке. Пустой topic означает поиск ключа
 * по словарям из настройки — это делает сам mpc.
 */
class EditableLexicon
{
    private \modX $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    public function isAllowed(string $topic): bool
    {
        return $topic === ''
            || in_array($topic, NameList::fromOption($this->modx, 'mpc_arbitrary_lexicon_topics'), true)
            || in_array($topic, (new TemplateMarkers($this->modx))->lexiconTopics(), true);
    }
}
