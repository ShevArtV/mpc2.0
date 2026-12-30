<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Lexicon\LexiconStore;
use MpcServices\Handlers\Support\ResourceWriteRequest;
use MpcServices\Handlers\Support\WriteRefused;
use MpcTests\Stubs\SiteStub;
use PHPUnit\Framework\TestCase;

/** Сайт для проверок записи: 1 — статическая страница, 2 — тип, 50 и 51 — статьи шаблона 7. */
abstract class ResourceWriteCase extends TestCase
{
    protected string $core;
    protected SiteStub $site;
    protected LexiconStore $lexicon;

    protected function setUp(): void
    {
        $this->core = (getenv('TMPDIR') ?: '/tmp') . '/write_' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->core . 'lexicon/ru', 0755, true);
        mkdir($this->core . 'lexicon/en', 0755, true);
        $this->lexicon = new LexiconStore($this->core . 'lexicon');
        $this->site = new SiteStub($this->core);
        $this->site->schemas = [
            'mpc_base' => [
                ['caption' => 'Настройки', 'fields' => $this->fields(['id', 'section_name', 'file_name', 'hide_section', 'is_static', 'base_only'])],
                ['caption' => 'Содержимое', 'fields' => []],
            ],
            'info' => [
                ['caption' => 'Настройки', 'fields' => $this->fields(['id', 'section_name', 'file_name', 'own_setting'])],
                ['caption' => 'Содержимое', 'fields' => json_encode(array_merge($this->fields(['title', 'subtitle']), [
                    ['field' => 'rows', 'inputTVtype' => 'migx', 'configs' => 'list'],
                    ['field' => 'empty_rows', 'inputTVtype' => 'migx', 'configs' => 'list'],
                    ['field' => 'img', 'inputTVtype' => 'migx', 'configs' => 'image'],
                ]))],
                ['caption' => 'Стили', 'fields' => $this->fields(['class_names'])],
            ],
            'list' => [['fields' => array_merge($this->fields(['name', 'text']), [
                ['field' => 'nested', 'inputTVtype' => 'migx', 'configs' => 'list'],
            ])]],
            'image' => [['fields' => $this->fields(['src', 'alt', 'title'])]],
        ];
        $this->site->page(1, 0, 1, [$this->section(['title' => 'info_title', 'class_names' => 'static-css'])]);
        $this->site->page(2, 1, 7, [
            $this->section(['position' => '3', 'class_names' => 'type-css']),
            $this->section(['MIGX_formname' => 'weighted', 'section_name' => 'weighted', 'lexicon_prefix' => 'info_weighted']),
        ]);
        $this->site->page(50, 5, 7, '');
        $this->site->page(51, 5, 7, '');
        $this->lexicon->write('ru', '2', ['info_title' => 'Тип', 'info_rows_name' => 'Строка', 'info_weighted_title' => 'Сосед']);
        $this->lexicon->write('en', '2', ['info_title' => 'Type', 'info_weighted_title' => 'Neighbour']);
        $this->lexicon->write('ru', '1', ['info_title' => 'Статика']);
        $this->lexicon->write('en', '1', ['info_title' => 'Static']);
    }

    protected function fields(array $names): array
    {
        return array_map(static fn(string $name): array => ['field' => $name, 'inputTVtype' => ''], $names);
    }

    protected function section(array $over = []): array
    {
        return $over + [
            'MIGX_id' => '1', 'MIGX_formname' => 'info', 'section_name' => 'info', 'file_name' => 'info.tpl',
            'lexicon_prefix' => 'info', 'position' => '', 'is_static' => '0', 'hide_section' => '0', 'copy_from_origin' => '0',
            'title' => 'info_title', 'subtitle' => '', 'class_names' => '',
            'rows' => '[{"MIGX_id":"1","name":"info_rows_name","text":"a"},{"MIGX_id":"2","name":"b","text":"b"}]',
            'empty_rows' => '', 'img' => '',
        ];
    }

    protected function request(): ResourceWriteRequest
    {
        return new ResourceWriteRequest($this->site, ['cascade' => static function (array $content, array $section): array {
            $set = array_filter(array_intersect_key($section, ['class_names' => 1, 'file_name' => 1, 'position' => 1, 'section_name' => 1]), 'strlen');
            return array_merge($content, $set);
        }]);
    }

    protected function field(array $over = []): array
    {
        return $this->request()->field($over + ['id' => 50, 'section' => 'info', 'fieldName' => 'title', 'value' => 'Новый']);
    }

    protected function row(array $over = []): array
    {
        return $this->request()->row($over + ['id' => 50, 'section' => 'info', 'parentField' => 'rows', 'op' => 'add']);
    }

    /** Отпечаток всех данных: поля всех страниц и файлы словарей. */
    protected function state(): string
    {
        $out = array_map(fn(int $id): string => $id . $this->site->raw($id), array_keys($this->site->pages));
        foreach (glob($this->core . 'lexicon/*/*.php') ?: [] as $file) {
            $out[] = $file . file_get_contents($file);
        }
        return hash('sha256', implode("\n", $out));
    }

    /** @return WriteRefused отказ, после которого данные прежние */
    protected function assertRefused(string $reason, callable $call): WriteRefused
    {
        $before = $this->state();
        try {
            $call();
        } catch (WriteRefused $e) {
            $this->assertSame('mpc_write_err_' . $reason, $e->getMessage());
            $this->assertSame($before, $this->state(), 'отказ изменил данные');
            return $e;
        }
        $this->fail('запись прошла, ожидался отказ ' . $reason);
    }
}
