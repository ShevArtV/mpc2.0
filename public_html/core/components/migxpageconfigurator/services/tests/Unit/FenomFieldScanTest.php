<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\FenomFieldScan;
use PHPUnit\Framework\TestCase;

/** Проверка полей перед включением защиты: разметка Fenom найдена, обычные значения не названы. */
class FenomFieldScanTest extends TestCase
{
    /** @dataProvider markup */
    public function testMarkupIsFound(string $value): void
    {
        self::assertTrue(FenomFieldScan::hasFenom($value));
    }

    public function markup(): array
    {
        return [
            ['{$x}'], ["{'a' | upper}"], ['{"a" | upper}'], ['{($a + 1)}'], ['{/if}'], ['{if $a}'], ['{include "x"}'],
            ['##$x}'], ["## 'a' | snippet}"], ['##!a}'], ['$_modx->resource.alias'], ['$resource.id'], ['{IF $a}'],
            ["{'k' | lexicon} {\$x}"],
        ];
    }

    /** @dataProvider plain */
    public function testPlainValueIsNotReported(string $value): void
    {
        self::assertFalse(FenomFieldScan::hasFenom($value));
    }

    public function plain(): array
    {
        return [
            [''], ['Цена $100'], ['{ color: red }'], ['a{color:red}'], ['a{color : red}'], ['{}'], ["{'k.a-b' | lexicon}"], ['# раз ## два'],
            ['{a, b}'], ['{a; b}'], ['#fff'], ['$_modx2'], ['$resources'], ["\xFF{ x"],
        ];
    }

    public function testNestedJsonIsReadByInnerFieldName(): void
    {
        $scan = new FenomFieldScan(' alt , ');
        $inner = json_encode([['img' => '{$a}', 'alt' => '{$b}'], ['img' => 'x']]);
        $scan->add('mpc_config', json_encode([['resources' => '$_modx->resource.alias', 'slides' => $inner, 'n' => 5]]), 'ресурс 1');
        $scan->add('mpc_config', '[["{$z}"]]', 'ресурс 2');
        $scan->add('mpc_config', '{"note":"{$n}"}', 'ресурс 3');
        $scan->add('img', '{$c}', 'ресурс 2');
        $scan->add('img', '{$c}', 'ресурс 2');

        self::assertSame([
            'img'        => ['where' => ['ресурс 1', 'ресурс 2'], 'count' => 3, 'sample' => '{$a}'],
            'mpc_config' => ['where' => ['ресурс 2'], 'count' => 1, 'sample' => '{$z}'],
            'note'       => ['where' => ['ресурс 3'], 'count' => 1, 'sample' => '{$n}'],
            'resources'  => ['where' => ['ресурс 1'], 'count' => 1, 'sample' => '$_modx->resource.alias'],
        ], $scan->result());
    }

    public function testAllowedFieldHidesItsWholeValue(): void
    {
        $scan = new FenomFieldScan('slides');
        $scan->add('slides', '[{"img":"{$a}"}]', 'ресурс 1');
        self::assertSame([], $scan->result());
    }

    public function testBrokenJsonIsCheckedAsText(): void
    {
        $scan = new FenomFieldScan();
        $scan->add('content', '{$a} [', 'ресурс 1');
        self::assertArrayHasKey('content', $scan->result());
    }

    public function testSampleIsOneShortLine(): void
    {
        $scan = new FenomFieldScan();
        $scan->add('a', " {\$a}\n\n" . str_repeat('я', 200), 'ресурс 1');
        $scan->add('b', "{\$a}\xFF" . str_repeat('z', 200), 'ресурс 1');
        self::assertSame('{$a} ' . str_repeat('я', 75), $scan->result()['a']['sample']);
        self::assertSame("{\$a}\xFF" . str_repeat('z', 75), $scan->result()['b']['sample']);
    }
}
