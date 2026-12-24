<?php

namespace MpcVEServices\Handlers\Support;

/** Список имён через запятую из системной настройки. */
class NameList
{
    /** @return string[] */
    public static function fromOption(\modX $modx, string $key): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', (string)$modx->getOption($key, null, ''))),
            'strlen'
        ));
    }
}
