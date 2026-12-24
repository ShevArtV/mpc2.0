<?php

/** Описание класса Fenom из pdoTools для статического анализа: пакет ставится на сайт отдельно. */
class Fenom
{
    /** @return callable|string|null */
    public function getModifier(string $modifier)
    {
        return null;
    }

    public function addModifier(string $modifier, callable $callback): self
    {
        return $this;
    }
}
