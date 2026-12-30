<?php

namespace MpcTests\Unit\Support;

/** Отказ происходит до записи: ни база, ни файлы словарей не меняются. */
class ResourceWriteRefusalTest extends ResourceWriteCase
{
    /** @dataProvider badIds */
    public function testIdIsStrict($id): void
    {
        $this->assertRefused('id', fn() => $this->field(['id' => $id]));
        $this->assertRefused('id', fn() => $this->row(['id' => $id]));
    }

    public function badIds(): array
    {
        return [[true], ['50abc'], [[50]], [-1], ['-1'], [0], ['0'], [''], [null], [50.0], ["50\n"], ['050'], ['99999999999']];
    }

    public function testMissingIdIsNotTakenFromOtherNames(): void
    {
        $sent = ['resourceId' => 51, 'object_id' => 51, 'resource' => 51, 'section' => 'info', 'fieldName' => 'title', 'value' => 'x'];
        $this->assertRefused('id', fn() => $this->request()->field($sent));
    }

    public function testRights(): void
    {
        $this->site->permission = false;
        $this->assertRefused('access', fn() => $this->field());
        $this->site->permission = true;
        $this->assertSame(['id' => 777], $this->assertRefused('access', fn() => $this->field(['id' => 777]))->params());
        $this->site->noSave = [50];
        $this->assertRefused('access', fn() => $this->field());
        $this->assertRefused('access', fn() => $this->row());
    }

    /** mxApi ставит пользователя без сессии админки: решают его права. */
    public function testRightsDoNotNeedManagerSession(): void
    {
        $this->site->user->session = false;
        $this->field();
        $this->assertNotSame([], $this->site->config(50));
        $this->site->permission = false;
        $this->assertRefused('access', fn() => $this->field());
        $this->site->permission = true;
        $this->site->noSave = [50];
        $this->assertRefused('access', fn() => $this->field());
    }

    public function testSourceMustBeReadable(): void
    {
        $this->site->noRead = [2];
        $this->assertSame(['id' => 2], $this->assertRefused('source_access', fn() => $this->field())->params());
        $this->site->noRead = [1];
        $this->site->page(50, 5, 7, [$this->section(['is_static' => '1'])]);
        $this->assertSame(['id' => 1], $this->assertRefused('source_access', fn() => $this->row())->params());
        $this->site->page(50, 5, 7, [$this->section()]);
        $this->field();
        $this->assertSame('Новый', $this->lexicon->read('ru', '50')['info_title'], 'своей секции источники не нужны');
    }

    public function testStaticPageHiddenByAclIsStillASource(): void
    {
        $this->site->page(50, 5, 7, [$this->section(['is_static' => '1'])]);
        unset($this->site->pages[1]);
        $this->assertRefused('source_access', fn() => $this->field());
    }

    public function testSourcePagesAreNotEditable(): void
    {
        $this->assertRefused('source_page', fn() => $this->field(['id' => 1]));
        $this->assertRefused('source_page', fn() => $this->field(['id' => 2]));
    }

    public function testServerDecidesTheLevel(): void
    {
        $others = [$this->site->raw(1), $this->site->raw(2), $this->site->raw(51)];
        $forced = ['level' => 'global', 'inherit' => 'type', 'type' => 'lexicon', 'raw' => 1, 'resourceId' => 51, 'isolate' => 0];
        $this->field($forced);
        $this->row($forced);
        $this->assertSame($others, [$this->site->raw(1), $this->site->raw(2), $this->site->raw(51)]);
        $this->assertSame('info_title', $this->site->config(50)[0]['title'], 'raw записал бы текст мимо словаря');
        $this->assertCount(3, json_decode($this->site->config(50)[0]['rows'], true));
    }

    /** @dataProvider badAddresses */
    public function testAddress(string $reason, string $call, array $over): void
    {
        $this->assertRefused($reason, fn() => $this->$call($over));
    }

    public function badAddresses(): array
    {
        return [
            'нет секции' => ['param', 'field', ['section' => '']],
            'секция не строка' => ['param', 'field', ['section' => ['info']]],
            'нет поля' => ['param', 'field', ['fieldName' => ' ']],
            'нет значения' => ['param', 'field', ['value' => null]],
            'неизвестная секция' => ['section', 'field', ['section' => 'nope']],
            'неизвестная секция у строки' => ['section', 'row', ['section' => 'nope']],
            'таблица без строки' => ['row_address', 'field', ['parentField' => 'rows']],
            'строка без таблицы' => ['row_address', 'field', ['idx' => 0]],
            'строка не число' => ['index', 'field', ['parentField' => 'rows', 'idx' => '1a']],
            'строки нет' => ['row', 'field', ['parentField' => 'rows', 'idx' => 2, 'fieldName' => 'name']],
            'неизвестная операция' => ['op', 'row', ['op' => 'drop']],
            'операция не строка' => ['op', 'row', ['op' => ['add']]],
            'удаление без номера' => ['index', 'row', ['op' => 'delete']],
            'удаление лишней' => ['row', 'row', ['op' => 'delete', 'idx' => 2]],
            'перенос без цели' => ['index', 'row', ['op' => 'move', 'fromIdx' => 0]],
            'перенос из лишней' => ['row', 'row', ['op' => 'move', 'fromIdx' => 5, 'toIdx' => 0]],
            'перенос в лишнюю' => ['row', 'row', ['op' => 'move', 'fromIdx' => 0, 'toIdx' => 5]],
            'путь не JSON' => ['path', 'field', ['path' => 'rows']],
            'путь без номера' => ['path', 'field', ['path' => [['field' => 'rows']]]],
            'путь без поля' => ['path', 'field', ['path' => [['field' => '', 'idx' => 0]]]],
            'шаг пути не объект' => ['path', 'field', ['path' => ['rows']]],
            'служебное is_static' => ['service_field', 'field', ['fieldName' => 'is_static']],
            'служебное MIGX_formname' => ['service_field', 'field', ['fieldName' => 'MIGX_formname']],
            'служебное section_name' => ['service_field', 'field', ['fieldName' => 'section_name']],
            'служебное lexicon_prefix' => ['service_field', 'field', ['fieldName' => 'lexicon_prefix']],
            'служебное file_name' => ['service_field', 'field', ['fieldName' => 'file_name']],
            'настройка общей формы' => ['service_field', 'field', ['fieldName' => 'base_only']],
            'настройка своей формы' => ['service_field', 'field', ['fieldName' => 'own_setting']],
            'номер строки MIGX' => ['service_field', 'field', ['fieldName' => 'MIGX_id', 'parentField' => 'rows', 'idx' => 0]],
            'опечатка' => ['unknown_field', 'field', ['fieldName' => 'titel']],
            'опечатка в строке' => ['unknown_field', 'field', ['fieldName' => 'nam', 'parentField' => 'rows', 'idx' => 0]],
            'опечатка в таблице' => ['unknown_field', 'row', ['parentField' => 'row']],
            'строка в тексте' => ['not_table', 'row', ['parentField' => 'title']],
            'поле строки в тексте' => ['not_table', 'field', ['parentField' => 'title', 'idx' => 0]],
            'текст в таблицу' => ['not_rows', 'field', ['fieldName' => 'rows', 'value' => 'текст']],
            'объект в таблицу' => ['not_rows', 'field', ['fieldName' => 'rows', 'value' => ['name' => 'a']]],
            'не строки в таблице' => ['not_rows', 'field', ['fieldName' => 'rows', 'value' => ['a']]],
            'чужое поле строки' => ['unknown_field', 'field', ['fieldName' => 'rows', 'value' => [['nam' => 'a']]]],
            'чужое поле вложенной' => ['unknown_field', 'field', ['fieldName' => 'rows', 'value' => [['nested' => '[{"x":"1"}]']]]],
            'список в ячейке' => ['not_text', 'field', ['fieldName' => 'rows', 'value' => [['name' => ['a']]]]],
            'список в тексте' => ['not_text', 'field', ['value' => ['a']]],
        ];
    }

    public function testUnknownFieldListsOnlyWritableOnes(): void
    {
        $e = $this->assertRefused('unknown_field', fn() => $this->field(['fieldName' => 'titel']));
        $this->assertSame(['field' => 'titel', 'fields' => 'title, subtitle, rows, empty_rows, img, class_names'], $e->params());
        $e = $this->assertRefused('section', fn() => $this->field(['section' => 'nope']));
        $this->assertSame(['section' => 'nope', 'sections' => 'info, weighted'], $e->params());
        $e = $this->assertRefused('row', fn() => $this->row(['op' => 'delete', 'idx' => 9]));
        $this->assertSame(['idx' => 9, 'field' => 'rows', 'count' => 2], $e->params());
    }

    public function testSectionWithoutSchema(): void
    {
        unset($this->site->schemas['info']);
        $this->assertSame(['config' => 'info'], $this->assertRefused('no_schema', fn() => $this->field())->params());
    }

    public function testDamagedConfigIsNotOverwritten(): void
    {
        $this->site->page(50, 5, 7, '[{"broken');
        $this->assertSame(['id' => 50], $this->assertRefused('config', fn() => $this->field())->params());
        $this->site->page(50, 5, 7, '');
        $this->site->page(2, 1, 7, 'мусор');
        $this->assertSame(['id' => 2], $this->assertRefused('config', fn() => $this->field())->params());
    }

    public function testPageWithoutType(): void
    {
        $this->site->page(50, 5, 99, '');
        $this->assertRefused('section', fn() => $this->field());
    }

    public function testSharedLexiconFile(): void
    {
        $writer = new \MpcServices\Handlers\Support\SectionLexiconCopy($this->lexicon, 'ru', static fn(int $id): string => 'one');
        $copy = new \MpcServices\Handlers\Support\PreparedSection($this->site->pages[50], $this->section(), '[]');
        $copy->lexicons = [2 => 'info'];
        $this->assertRefused('lexicon_file', fn() => $writer->save($copy, 50, static fn(): bool => true));
    }

    public function testFailedSaveReturnsLexicon(): void
    {
        $this->lexicon->write('ru', '50', ['old' => 'Своё']);
        $this->site->database = static fn(): bool => false;
        $this->assertRefused('storage', fn() => $this->field());
        $this->site->config['mpc_use_lexicons'] = $this->site->_systemConfig['mpc_use_lexicons'] = false;
        $this->assertRefused('storage', fn() => $this->field());
    }

    public function testBusyQueue(): void
    {
        $this->site->lockBusy = true;
        $this->assertRefused('busy', fn() => $this->field());
        $this->assertRefused('busy', fn() => $this->row());
        $this->assertCount(2, $this->site->locks, 'чужую очередь освобождать нельзя');
    }

    public function testQueueIsSharedWithEditorAndReleased(): void
    {
        $name = 'mpcve_' . md5('site|modx_');
        $expected = ['SELECT GET_LOCK(?, 10) ' . $name, 'SELECT RELEASE_LOCK(?) ' . $name];
        $this->field();
        $this->assertSame($expected, $this->site->locks);
        $this->site->locks = [];
        $this->assertRefused('section', fn() => $this->field(['section' => 'nope']));
        $this->assertSame($expected, $this->site->locks, 'после отказа очередь свободна');
    }

    /** Каждый отказ объяснён на обоих языках теми подстановками, что приходят. */
    public function testEveryRefusalHasText(): void
    {
        $root = dirname(__DIR__, 4);
        $reasons = [];
        foreach (glob($root . '/services/custom/Handlers/Support/*.php') ?: [] as $file) {
            preg_match_all("/new WriteRefused\\('(\\w+)'/", (string)file_get_contents($file), $m);
            $reasons = array_merge($reasons, $m[1]);
        }
        $this->assertGreaterThan(20, count(array_unique($reasons)));
        foreach (['ru', 'en'] as $lang) {
            $_lang = [];
            include $root . "/lexicon/{$lang}/default.inc.php";
            foreach ($reasons as $reason) {
                $this->assertNotEmpty($_lang['mpc_write_err_' . $reason] ?? '', "{$lang}: {$reason}");
            }
        }
    }
}
