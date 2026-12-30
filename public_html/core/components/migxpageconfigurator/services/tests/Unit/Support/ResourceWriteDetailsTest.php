<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Support\WriteAddress;

/** Что именно назвал отказ и как читаются схема, место и номер секции в нестандартных данных. */
class ResourceWriteDetailsTest extends ResourceWriteCase
{
    /** @dataProvider refusals */
    public function testRefusalNamesTheCause(string $reason, array $params, string $call, array $over): void
    {
        $this->assertSame($params, $this->assertRefused($reason, fn() => $this->$call($over))->params());
    }

    public function refusals(): array
    {
        $rows = static fn(string $json): array => ['fieldName' => 'rows', 'value' => $json];
        $inRow = 'name, text, nested';
        return [
            'нет значения' => ['param', ['param' => 'value'], 'field', ['value' => null]],
            'пустое имя поля' => ['param', ['param' => 'fieldName'], 'field', ['fieldName' => ' ']],
            'кривой индекс' => ['index', ['param' => 'idx'], 'row', ['op' => 'delete', 'idx' => '1x']],
            'массив в текст' => ['not_text', ['field' => 'title'], 'field', ['value' => ['a']]],
            'служебное поле' => ['service_field', ['field' => 'own_setting'], 'field', ['fieldName' => 'own_setting']],
            'служебное поле в пути' => ['service_field', ['field' => 'own_setting'], 'field',
                ['path' => [['field' => 'own_setting', 'idx' => 0]], 'fieldName' => 'name']],
            'строки в текстовом поле' => ['not_table', ['field' => 'title'], 'row', ['parentField' => 'title']],
            'объект вместо списка' => ['not_rows', ['field' => 'rows'], 'field', $rows('{"a":{"name":"x"}}')],
            'строка не объект' => ['not_rows', ['field' => 'rows'], 'field', $rows('["x"]')],
            'чужое поле после MIGX_id' => ['unknown_field', ['field' => 'rows.zzz', 'fields' => $inRow], 'field', $rows('[{"MIGX_id":"1","zzz":"1"}]')],
            'чужое поле вложенной таблицы' => ['unknown_field', ['field' => 'rows.nested.zzz', 'fields' => $inRow], 'field', $rows('[{"nested":[{"zzz":"1"}]}]')],
            'массив в тексте вложенной таблицы' => ['not_text', ['field' => 'rows.nested.name'], 'field', $rows('[{"nested":[{"name":["x"]}]}]')],
            'вложенная таблица не список' => ['not_rows', ['field' => 'rows.nested'], 'field', $rows('[{"nested":{"a":[]}}]')],
        ];
    }

    public function testSourcePageIsNamed(): void
    {
        $this->assertSame(['id' => 2], $this->assertRefused('source_page', fn() => $this->field(['id' => 2]))->params());
    }

    /** Список секций в отказе: обе стороны, без повторов и безымянных */
    public function testUnknownSectionListsKnownOnes(): void
    {
        $this->site->page(50, 5, 7, [$this->section(), $this->section(['section_name' => '']), $this->section(['section_name' => 'own'])]);
        $this->assertSame(['section' => 'nope', 'sections' => 'info, own, weighted'],
            $this->assertRefused('section', fn() => $this->field(['section' => 'nope']))->params());
    }

    /** Прежнее поле мимо схемы допустимо, но следующее за ним новое — нет */
    public function testKnownExtraFieldDoesNotOpenTheRest(): void
    {
        $this->site->page(50, 5, 7, [$this->section(['rows' => '[{"MIGX_id":"1","extra":"1"}]'])]);
        $e = $this->assertRefused('unknown_field', fn() => $this->field(['fieldName' => 'rows', 'value' => '[{"extra":"2","zzz":"1"}]']));
        $this->assertSame('rows.zzz', $e->params()['field']);
    }

    public function testMigxModelPath(): void
    {
        $this->field();
        $this->assertSame(['migx' => $this->core . 'components/migx/model/'], $this->site->packages);
    }

    /** Схема берётся по MIGX_formname, без него — по section_name */
    public function testSchemaName(): void
    {
        $this->site->page(50, 5, 7, [$this->section(['section_name' => 'renamed'])]);
        $this->field(['section' => 'renamed']);
        $this->assertCount(1, $this->site->config(50));
        foreach ([['MIGX_formname' => ''], ['MIGX_formname' => null]] as $over) {
            $this->site->page(50, 5, 7, [array_filter($this->section($over), static fn($v): bool => $v !== null)]);
            $this->field();
            $this->assertCount(1, $this->site->config(50));
        }
        $nameless = $this->section(['MIGX_formname' => 'nope']);
        unset($nameless['MIGX_formname'], $nameless['section_name']);
        $this->site->page(50, 5, 7, [$nameless]);
        $this->field();
        $this->assertCount(2, $this->site->config(50), 'безымянная секция не подходит ни под какое имя');
    }

    /** Мусор в схеме и вкладки с именами вместо номеров не мешают правке и не попадают в подсказку */
    public function testUntidySchema(): void
    {
        $info = $this->site->schemas['info'];
        $this->site->schemas['info'] = ['settings' => $info[0], 'junk' => 'x', 'content' => ['fields' => ['x', ['caption' => 'без имени'], ['field' => 'title']]]];
        $e = $this->assertRefused('unknown_field', fn() => $this->field(['fieldName' => 'zzz']));
        $this->assertSame('own_setting, title', $e->params()['fields']);
        $this->field();
        $this->assertCount(1, $this->site->config(50));
    }

    public function testBlankConfigIsEmpty(): void
    {
        $this->site->page(50, 5, 7, " \n");
        $this->field();
        $this->assertSame('info', $this->site->config(50)[0]['section_name']);
    }

    /** Без ключа position место считается по порядку, как при показе */
    public function testMissingPosition(): void
    {
        $first = $this->section(['section_name' => 'first', 'MIGX_formname' => 'first']);
        $second = $this->section();
        unset($first['position'], $second['position']);
        $this->site->page(2, 1, 7, [$first, $second]);
        $this->field();
        $this->assertSame(2, $this->site->config(50)[1]['position']);
    }

    public function testTextIdOfNeighbourDoesNotBreakNumbering(): void
    {
        $this->site->page(50, 5, 7, [$this->section(['MIGX_id' => 'abc', 'section_name' => 'own', 'MIGX_formname' => 'own'])]);
        $this->field();
        $this->assertSame('1', $this->site->config(50)[1]['MIGX_id']);
    }

    /** Копируются все тексты секции, но не соседа, у которого имя словаря — в MIGX_formname */
    public function testNeighbourPrefixFromFormName(): void
    {
        $neighbour = $this->section(['MIGX_formname' => 'info_weighted', 'section_name' => 'weighted']);
        unset($neighbour['lexicon_prefix']);
        $this->site->page(2, 1, 7, ['мусор', $this->section(), $neighbour]);
        $this->lexicon->write('ru', '2', ['info_title' => 'Тип', 'info_orphan' => 'Без поля', 'info_weighted_title' => 'Сосед']);
        $this->field(['fieldName' => 'subtitle']);
        $copy = $this->lexicon->read('ru', '50');
        $this->assertSame('Без поля', $copy['info_orphan'] ?? null);
        $this->assertArrayNotHasKey('info_weighted_title', $copy);
    }

    /** База не выполнила запрос очереди — отказ, а не запись без очереди */
    public function testQueueWithoutAnswer(): void
    {
        $this->site->lockDown = true;
        $this->assertRefused('busy', fn() => $this->field());
    }

    /** Отказ самой записи доходит до вызывающего вместе с причиной */
    public function testWriterFailureIsReported(): void
    {
        $this->site->page(50, 5, 7, [$this->section()]);
        $this->lexicon->write('ru', '50', ['info_title' => 'Свой']);
        chmod($this->core . 'lexicon/ru', 0555);
        $raw = $this->site->raw(50);
        try {
            $this->field();
            $this->fail('нет отказа');
        } catch (\MpcServices\Handlers\Support\WriteRefused $e) {
            $this->assertSame('mpc_write_err_failed', $e->getMessage());
            $this->assertNotSame('', $e->params()['reason']);
        } finally {
            chmod($this->core . 'lexicon/ru', 0755);
        }
        $this->assertSame($raw, $this->site->raw(50));
    }

    public function testQueueClosesItsQueries(): void
    {
        $this->field();
        $this->assertNotSame([], $this->site->locks);
        $this->assertGreaterThan(0, $this->site->reads);
        $this->assertSame($this->site->closed, count($this->site->locks) + $this->site->reads);
    }

    /** Адрес по пути: пары parentField и idx в нём нет */
    public function testAddressOfField(): void
    {
        $path = [['field' => 'rows', 'idx' => 0]];
        $address = WriteAddress::field(50, ['section' => 'info', 'fieldName' => 'name', 'path' => $path]);
        ksort($address);
        $this->assertSame(['fieldName', 'path', 'resourceId', 'section', 'type'], array_values(array_intersect(array_keys($address), ['fieldName', 'path', 'resourceId', 'section', 'type', 'parentField', 'idx'])));
        $this->assertSame('field', $address['type']);
    }
}
