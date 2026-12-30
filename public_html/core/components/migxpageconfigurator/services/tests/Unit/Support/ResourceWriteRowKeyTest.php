<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\FieldWriter;

/** Номер строки и её ключ расходятся после delete, move и add: новая запись не должна забрать чужой ключ. */
class ResourceWriteRowKeyTest extends ResourceWriteCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->page([
            ['MIGX_id' => '1', 'name' => 'info_rows_name', 'text' => 'info_rows_text'],
            ['MIGX_id' => '2', 'name' => 'info_rows_1_name_1', 'text' => 'info_rows_1_text_1'],
        ]);
        $this->lexicon->write('ru', '50', [
            'info_title' => 'Т', 'info_rows_name' => 'A', 'info_rows_text' => 'a', 'info_rows_1_name_1' => 'B', 'info_rows_1_text_1' => 'b',
        ]);
    }

    private function page(array $rows, array $next = []): void
    {
        $this->site->page(50, 5, 7, array_merge([$this->section(['rows' => json_encode($rows)])], $next));
    }

    private function rows(): array
    {
        return json_decode($this->site->config(50)[0]['rows'], true);
    }

    /** @param string[] $names что посетитель видит в строках; заодно у каждой строки свой ключ */
    private function assertShown(array $names, string $field = 'name'): void
    {
        $words = $this->lexicon->read('ru', '50');
        $keys = array_column($this->rows(), $field);
        $this->assertSame($names, array_map(static fn(string $key): string => $words[$key] ?? $key, $keys));
        $filled = array_filter($keys, 'strlen');
        $this->assertSame($filled, array_unique($filled), 'ключи повторяются');
    }

    private function name(int $idx, string $value, string $field = 'name'): void
    {
        $this->field(['parentField' => 'rows', 'idx' => $idx, 'fieldName' => $field, 'value' => $value]);
    }

    public function testDeleteAddFill(): void
    {
        $this->row(['op' => 'delete', 'idx' => 0]);
        $this->row();
        $this->name(1, 'C');
        $this->name(1, 'c', 'text');
        $this->assertShown(['B', 'C']);
        $this->assertShown(['b', 'c'], 'text');
        $this->assertSame(['info_rows_1_name_1', 'info_rows_1_name_1_1'], array_column($this->rows(), 'name'));
        $this->name(1, 'C2');
        $this->name(0, 'B2');
        $this->assertShown(['B2', 'C2']);
    }

    public function testAddMoveFill(): void
    {
        $this->row();
        $this->row(['op' => 'move', 'fromIdx' => 2, 'toIdx' => 0]);
        $this->name(0, 'C');
        $this->assertShown(['C', 'A', 'B']);
        $this->row(['op' => 'move', 'fromIdx' => 0, 'toIdx' => 2]);
        $this->row(['op' => 'delete', 'idx' => 0]);
        $this->row();
        $this->name(2, 'D');
        $this->assertShown(['B', 'C', 'D']);
    }

    /** @dataProvider tables */
    public function testDeleteThenWholeTable(array $sent, array $shown): void
    {
        $this->row(['op' => 'delete', 'idx' => 0]);
        $rows = array_map(static fn(string $name): array => ['name' => $name], $sent);
        foreach ([$rows, json_encode($rows)] as $value) {
            $this->field(['fieldName' => 'rows', 'value' => $value]);
            $this->assertShown($shown);
        }
    }

    public function tables(): array
    {
        return [
            'тексты' => [['B2', 'C'], ['B2', 'C']],
            'сосед ключом' => [['info_rows_1_name_1', 'C'], ['B', 'C']],
            'новая перед соседом' => [['C', 'info_rows_1_name_1'], ['C', 'B']],
            'ключ удалённой строки' => [['C', 'D', 'info_rows_name'], ['C', 'D', 'A']],
        ];
    }

    public function testMoveThenWholeTable(): void
    {
        $this->row();
        $this->row(['op' => 'move', 'fromIdx' => 2, 'toIdx' => 0]);
        $this->field(['fieldName' => 'rows', 'value' => [['name' => 'C'], ['name' => 'A2'], ['name' => 'B2'], ['name' => 'D']]]);
        $this->assertShown(['C', 'A2', 'B2', 'D']);
    }

    /** Прислали ключ, которого на странице уже нет, а текст в словаре остался: новой строке его не отдавать. */
    public function testSentKeyMissingOnThePageIsBusy(): void
    {
        $this->page([]);
        $this->field(['fieldName' => 'rows', 'value' => [['name' => 'C'], ['name' => 'info_rows_name']]]);
        $this->assertShown(['C', 'A']);
    }

    /** Две строки с одним ключом оставляет редактор: правка одной не меняет другую. */
    public function testSharedKeyIsSplit(): void
    {
        $twins = [['MIGX_id' => '1', 'name' => 'info_rows_name'], ['MIGX_id' => '2', 'name' => 'info_rows_name']];
        $this->page($twins);
        $this->name(1, 'B');
        $this->assertShown(['A', 'B']);
        $this->page($twins);
        $this->field(['fieldName' => 'rows', 'value' => [['name' => 'A2'], ['name' => 'B2']]]);
        $this->assertShown(['A2', 'B2']);
    }

    /** Префикс соседней секции совпал с именем таблицы: ключ построен тот же, а поле чужое. */
    public function testKeyOfAnotherSectionIsBusy(): void
    {
        $next = $this->section(['MIGX_id' => '2', 'MIGX_formname' => 'other', 'section_name' => 'other', 'lexicon_prefix' => 'info_rows', 'title' => 'info_rows_name']);
        $this->page([['MIGX_id' => '1', 'name' => '']], [$next]);
        $this->name(0, 'C');
        $this->assertShown(['C']);
        $this->assertSame('A', $this->lexicon->read('ru', '50')['info_rows_name']);
    }

    /** Копия секции с тем же префиксом делит ключи с первой: прежний ключ поля остаётся, как в редакторе. */
    public function testTwinSectionKeepsItsKey(): void
    {
        $this->page([['MIGX_id' => '1', 'name' => 'info_rows_name']], [$this->section(['MIGX_id' => '2', 'section_name' => 'info_2'])]);
        $this->name(0, 'C');
        $this->assertSame(['info_rows_name'], array_column($this->rows(), 'name'));
    }

    /** Ключ есть у поля, но в словаре его нет: он свой, второй не заводится. */
    public function testOwnKeyWithoutATextIsReused(): void
    {
        $this->lexicon->write('ru', '50', ['info_title' => 'Т']);
        $this->name(0, 'C');
        $this->assertSame('info_rows_name', $this->rows()[0]['name']);
        $this->assertShown(['C', 'info_rows_1_name_1']);
    }

    /** На ключ без текста ссылается другая строка: занимать его нельзя, иначе её текст появится из чужого. */
    public function testKeyWithoutATextIsStillBusy(): void
    {
        $this->lexicon->write('ru', '50', ['info_title' => 'Т']);
        $this->row(['op' => 'delete', 'idx' => 0]);
        $this->row();
        $this->name(1, 'C');
        $this->assertShown(['info_rows_1_name_1', 'C']);
    }

    /** Редактор работает как прежде: ключ у него строится по номеру строки. */
    public function testEditorIsUnchanged(): void
    {
        $writer = new FieldWriter($this->site, ['culture' => 'ru']);
        $address = ['level' => 'resource', 'resourceId' => 50, 'section' => 'info', 'parentField' => 'rows'];
        $writer->writeRowOp($address + ['op' => 'delete', 'idx' => 0]);
        $writer->writeRowOp($address + ['op' => 'add']);
        $writer->write($address + ['type' => 'field', 'idx' => 1, 'fieldName' => 'name'], 'C');
        $this->assertSame(['info_rows_1_name_1', 'info_rows_1_name_1'], array_column($this->rows(), 'name'));
    }
}
