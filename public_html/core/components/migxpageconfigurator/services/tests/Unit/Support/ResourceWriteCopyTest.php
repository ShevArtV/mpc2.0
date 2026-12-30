<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\FieldWriter;

/** Правка унаследованной секции меняет только саму страницу. */
class ResourceWriteCopyTest extends ResourceWriteCase
{
    public function testInheritedFieldChangesOnlyThePage(): void
    {
        $others = [$this->site->raw(1), $this->site->raw(2), $this->site->raw(51)];
        $type = $this->lexicon->read('ru', '2');

        $this->assertSame(['id' => 50, 'section' => 'info'], $this->field());

        $this->assertSame($others, [$this->site->raw(1), $this->site->raw(2), $this->site->raw(51)]);
        $this->assertSame($type, $this->lexicon->read('ru', '2'));
        $section = $this->site->config(50)[0];
        $this->assertSame('info_title', $section['title']);
        $this->assertSame('type-css', $section['class_names']);
        $this->assertSame(3, $section['position']);
        $this->assertSame(
            ['info_rows_name' => 'Строка', 'info_title' => 'Новый'],
            $this->lexicon->read('ru', '50'),
            'ключей соседней секции info_weighted быть не должно'
        );
        $this->assertSame(['info_title' => 'Type'], $this->lexicon->read('en', '50'));
        $this->assertContains(['lexicon_topics' => []], $this->site->refreshed);
    }

    /** Соседняя секция известна только статье: префикс всё равно отличает её ключи. */
    public function testNeighbourPrefixIsKnownFromEveryPage(): void
    {
        foreach ([1, 2, 50] as $id) {
            $this->setUp();
            $neighbour = $this->section(['MIGX_formname' => 'x', 'section_name' => 'x', 'lexicon_prefix' => 'info_weighted']);
            $static = $id === 1 ? '1' : '0';
            $this->site->page(2, 1, 7, [$this->section(['is_static' => $static])]);
            $this->site->page($id, [1 => 0, 2 => 1, 50 => 5][$id], 7, array_merge(
                $id === 50 ? [] : [$this->section(['is_static' => $id === 2 ? '0' : $static])],
                [$neighbour]
            ));
            $this->field();
            $this->assertArrayNotHasKey('info_weighted_title', $this->lexicon->read('ru', '50'), "соседа знает страница {$id}");
        }
    }

    public function testStaticSectionOfTypeTakesContentFromStaticPage(): void
    {
        $this->site->page(2, 1, 7, [$this->section([
            'is_static' => '1', 'title' => 'старое', 'class_names' => 'type-css', 'MIGX_id' => '9',
        ])]);
        $this->site->page(1, 0, 1, [$this->section(['subtitle' => 'со статики', 'file_name' => 'static.tpl', 'hide_section' => '1', 'position' => '8'])]);
        $this->lexicon->write('ru', '1', ['info_title' => 'Статика', 'info_weighted_title' => 'Сосед']);

        $this->field(['fieldName' => 'class_names', 'value' => 'new-css']);

        $section = $this->site->config(50)[0];
        $this->assertSame('0', $section['is_static']);
        $this->assertSame('со статики', $section['subtitle']);
        $this->assertSame('info_title', $section['title']);
        $this->assertSame('info.tpl', $section['file_name']);
        $this->assertSame('0', $section['hide_section'], 'скрытие берётся у типа');
        $this->assertSame(1, $section['position']);
        $this->assertSame('1', $section['MIGX_id']);
        $this->assertSame('Статика', $this->lexicon->read('ru', '50')['info_title']);
        $this->assertSame('Static', $this->lexicon->read('en', '50')['info_title']);
    }

    public function testOwnStaticSectionKeepsItsPlaceAndStyles(): void
    {
        $other = $this->section(['MIGX_formname' => 'other', 'section_name' => 'other', 'lexicon_prefix' => 'other']);
        $own = $this->section(['is_static' => '1', 'MIGX_id' => '6', 'position' => '4', 'class_names' => 'own-css', 'title' => 'x']);
        $this->site->page(50, 5, 7, [$other, $own]);
        $this->lexicon->write('ru', '50', ['other_title' => 'Своё']);

        $this->field();

        $config = $this->site->config(50);
        $this->assertSame($other, $config[0]);
        $this->assertCount(2, $config);
        $this->assertSame(
            ['6', '4', 'own-css', '0', 'info_title'],
            [$config[1]['MIGX_id'], $config[1]['position'], $config[1]['class_names'], $config[1]['is_static'], $config[1]['title']]
        );
        $this->assertSame(['info_title' => 'Новый', 'other_title' => 'Своё'], $this->lexicon->read('ru', '50'));
        $this->assertSame(['info_title' => 'Static'], $this->lexicon->read('en', '50'));
    }

    public function testStaticSectionMissingOnStaticPageKeepsOwnContent(): void
    {
        $this->site->page(1, 0, 1, '');
        $this->site->page(50, 5, 7, [$this->section(['is_static' => '1', 'subtitle' => 'своё'])]);

        $this->field();

        $this->assertSame(['0', 'своё'], [$this->site->config(50)[0]['is_static'], $this->site->config(50)[0]['subtitle']]);
    }

    public function testBusyIndexGetsNewKeyAndId(): void
    {
        $other = $this->section(['MIGX_formname' => 'other', 'section_name' => 'other', 'MIGX_id' => '7']);
        $this->site->page(50, 5, 7, [$other]);

        $this->field();
        $this->field();

        $config = $this->site->config(50);
        $this->assertSame([0, 1], array_keys($config), 'повтор не добавляет вторую копию');
        $this->assertSame($other, $config[0]);
        $this->assertSame(['info', '8'], [$config[1]['section_name'], $config[1]['MIGX_id']]);
    }

    /** Показ нумерует пустые места по порядку среди пустых; в копии порядок уже другой. */
    public function testEmptyPositionIsCountedAsOnThePage(): void
    {
        $this->site->page(2, 1, 7, [
            $this->section(['section_name' => 'a', 'MIGX_formname' => 'a', 'position' => '5']),
            $this->section(['section_name' => 'b', 'MIGX_formname' => 'b']),
            $this->section(),
        ]);

        $this->field();

        $this->assertSame([2 => 2], array_map(static fn(array $s): int => $s['position'], $this->site->config(50)));
    }

    public function testCopyFromOriginIsDropped(): void
    {
        $this->site->page(50, 5, 7, [$this->section(['copy_from_origin' => '1'])]);
        $this->lexicon->write('ru', '50', ['info_title' => 'Старое']);

        $this->field();

        $this->assertSame('0', $this->site->config(50)[0]['copy_from_origin']);
        $this->assertSame(['info_title' => 'Новый'], $this->lexicon->read('ru', '50'));
    }

    public function testOwnSectionIsWrittenLikeTheEditorDoes(): void
    {
        $raw = '[ ' . json_encode($this->section()) . ' ]';
        $this->site->page(50, 5, 7, $raw);
        $this->lexicon->write('ru', '50', ['info_title' => 'Старое']);
        $this->site->page(51, 5, 7, $raw);
        $this->lexicon->write('ru', '51', ['info_title' => 'Старое']);

        $this->field();
        $this->field(['fieldName' => 'subtitle', 'value' => 'Подзаголовок']);
        $this->field(['fieldName' => 'name', 'parentField' => 'rows', 'idx' => '1', 'value' => 'Имя']);
        $editor = new FieldWriter($this->site);
        $address = ['type' => 'field', 'level' => 'resource', 'resourceId' => 51, 'section' => 'info'];
        $editor->write($address + ['fieldName' => 'title'], 'Новый');
        $editor->write($address + ['fieldName' => 'subtitle'], 'Подзаголовок');
        $editor->write($address + ['fieldName' => 'name', 'parentField' => 'rows', 'idx' => 1], 'Имя');

        $this->assertSame($this->site->raw(51), $this->site->raw(50));
        $this->assertSame($this->lexicon->read('ru', '51'), $this->lexicon->read('ru', '50'));
    }
}
