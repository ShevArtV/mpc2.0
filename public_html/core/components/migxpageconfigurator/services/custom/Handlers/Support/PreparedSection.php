<?php

namespace MpcServices\Handlers\Support;

/** Секция страницы, готовая к правке, — ещё в памяти, ничего не записано. */
final class PreparedSection
{
    public object $resource;
    public array $section;
    /** mpc_config страницы вместе с этой секцией */
    public string $json;
    /** Отличается ли он от записанного */
    public bool $changed = false;
    /** @var int[] страницы, с которых взята секция: их надо иметь право читать */
    public array $sources = [];
    /** @var array<int,string> откуда копировать словарь: id страницы => префикс секции на ней */
    public array $lexicons = [];
    /** @var string[] префиксы всех секций рядом: по ним отличают `info` от `info_weighted` */
    public array $prefixes = [];

    public function __construct(object $resource, array $section, string $json)
    {
        $this->resource = $resource;
        $this->section = $section;
        $this->json = $json;
    }
}
