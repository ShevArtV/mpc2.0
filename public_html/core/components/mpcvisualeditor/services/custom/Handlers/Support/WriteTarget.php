<?php

namespace MpcVEServices\Handlers\Support;

/** Куда на самом деле уйдёт запись: уровень и ресурс. */
class WriteTarget
{
    public string $level;
    public int $resourceId;

    public function __construct(string $level, int $resourceId)
    {
        $this->level = $level;
        $this->resourceId = $resourceId;
    }

    /** Общий ресурс — страница-тип или статичные блоки, правка видна на многих страницах. */
    public function isShared(): bool
    {
        return $this->level !== TargetResolver::RESOURCE;
    }
}
