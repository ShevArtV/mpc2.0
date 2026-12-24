<?php

namespace MpcVEServices\Handlers\Support;

/** Куда на самом деле уйдёт запись: уровень и ресурс. */
class WriteTarget
{
    public string $level;
    public int $resourceId;
    private bool $shared;

    public function __construct(string $level, int $resourceId, bool $shared)
    {
        $this->level = $level;
        $this->resourceId = $resourceId;
        $this->shared = $shared;
    }

    /**
     * Общий ресурс — страница-тип или статичные блоки: правка видна на многих страницах.
     * Он остаётся общим, даже если открыт в редакторе как обычная страница.
     */
    public function isShared(): bool
    {
        return $this->shared;
    }
}
