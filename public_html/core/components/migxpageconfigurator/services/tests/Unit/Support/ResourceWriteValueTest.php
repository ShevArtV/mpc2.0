<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\FieldWriter;
use MpcServices\Handlers\Support\ContextSettings;

/** Значения, строки таблиц, медиазаписи и настройки контекста. */
class ResourceWriteValueTest extends ResourceWriteCase
{
    private function rows(int $id = 50): array
    {
        return json_decode($this->site->config($id)[0]['rows'], true);
    }

    public function testRowOperationsMatchTheEditor(): void
    {
        $this->site->page(51, 5, 7, [$this->section()]);
        $editor = new FieldWriter($this->site);
        $address = ['level' => 'resource', 'resourceId' => 51, 'section' => 'info', 'parentField' => 'rows'];
        foreach ([['op' => 'add'], ['op' => 'move', 'fromIdx' => 0, 'toIdx' => 2], ['op' => 'delete', 'idx' => 0]] as $op) {
            $this->row($op);
            $editor->writeRowOp($address + $op);
            $this->assertSame($this->rows(51), $this->rows(), $op['op']);
        }
        $this->assertSame('info_rows_name', $this->rows()[1]['name']);
        $this->assertSame('Строка', $this->lexicon->read('ru', '50')['info_rows_name']);
        $this->assertContains(['lexicon_topics' => []], $this->site->refreshed);
    }

    public function testLastRowIsClearedAndReused(): void
    {
        $this->row(['op' => 'delete', 'idx' => 0]);
        $this->row(['op' => 'delete', 'idx' => '0']);
        $this->assertSame([['MIGX_id', 'name', 'text']], array_map('array_keys', $this->rows()));
        $this->assertSame('', $this->rows()[0]['name']);
        $this->row();
        $this->assertCount(2, $this->rows());
        $this->assertSame(['name', 'text'], array_values(array_diff(array_keys($this->rows()[1]), ['MIGX_id'])));
    }

    public function testEmptyFieldAndEmptyTable(): void
    {
        $this->field(['fieldName' => 'subtitle', 'value' => 'Текст']);
        $this->row(['parentField' => 'empty_rows']);
        $section = $this->site->config(50)[0];
        $this->assertSame('info_subtitle', $section['subtitle']);
        $this->assertSame('Текст', $this->lexicon->read('ru', '50')['info_subtitle']);
        $this->assertCount(1, json_decode($section['empty_rows'], true));
    }

    public function testNestedTable(): void
    {
        $path = [['field' => 'rows', 'idx' => 1]];
        $this->row(['path' => json_encode($path), 'parentField' => 'nested']);
        $this->field(['path' => array_merge($path, [['field' => 'nested', 'idx' => '0']]), 'fieldName' => 'text', 'value' => 'глубже']);
        $nested = $this->rows()[1]['nested'];
        $nested = is_string($nested) ? json_decode($nested, true) : $nested;
        $key = $nested[0]['text'];
        $this->assertSame('глубже', $this->lexicon->read('ru', '50')[$key]);
        $this->assertRefused('row', fn() => $this->field(['path' => [['field' => 'rows', 'idx' => 0], ['field' => 'nested', 'idx' => 0]], 'fieldName' => 'text']));
    }

    /** @dataProvider tableValues */
    public function testWholeTable($value, string $stored): void
    {
        $this->lexiconsOff();
        $this->field(['fieldName' => 'rows', 'value' => $value]);
        $saved = $this->site->config(50)[0]['rows'];
        $this->assertSame($stored, is_array($saved) ? json_encode($saved, JSON_UNESCAPED_UNICODE) : $saved);
    }

    public function tableValues(): array
    {
        return [
            'список' => [[['MIGX_id' => '1', 'name' => 'Имя', 'nested' => [['text' => 'я']]]], '[{"MIGX_id":"1","name":"Имя","nested":[{"text":"я"}]}]'],
            'строка JSON' => ['[{"name":"a"}]', '[{"name":"a"}]'],
            'пустая' => ['', ''],
            'пустой список' => [[], '[]'],
            'пустой список строкой' => ['[]', '[]'],
        ];
    }

    /** Поле строки, заведённое сайтом мимо схемы, правкой таблицы не теряется — и во вложенной тоже. */
    public function testExistingExtraRowFieldsAreAllowed(): void
    {
        $this->lexiconsOff();
        $this->site->page(50, 5, 7, [$this->section(['rows' => '[{"name":"a","extra":"1","nested":"[{\"deep\":\"1\"}]"}]'])]);
        $value = '[{"name":"b","extra":"2","nested":[{"deep":"2"}]}]';
        $this->field(['fieldName' => 'rows', 'value' => $value]);
        $this->assertSame('b', $this->rows()[0]['name']);
        $this->assertSame('2', $this->rows()[0]['extra']);
        $this->assertRefused('unknown_field', fn() => $this->field(['fieldName' => 'rows', 'value' => '[{"deep":"2"}]']));
    }

    public function testScalarsAreStoredAsText(): void
    {
        $this->lexiconsOff();
        foreach ([[true, '1'], [false, '0'], [5, '5'], ['', ''], ['0', '0']] as [$value, $stored]) {
            $this->field(['value' => $value]);
            $this->assertSame($stored, $this->site->config(50)[0]['title']);
        }
    }

    public function testMediaRecordGoesToPageLexicon(): void
    {
        $record = '[{"MIGX_id":"1","src":"info_img_src","alt":"info_img_alt","title":""}]';
        $this->site->page(2, 1, 7, [$this->section(['img' => $record])]);
        $source = ['info_title' => 'Тип', 'info_img_src' => 'old.jpg', 'info_img_alt' => 'Старое'];
        $this->lexicon->write('ru', '2', $source);

        $this->field(['fieldName' => 'img', 'value' => [['MIGX_id' => '1', 'src' => 'new.jpg', 'alt' => 'Новое', 'title' => '']]]);

        $saved = $this->lexicon->read('ru', '50');
        $this->assertSame(['new.jpg', 'Новое'], [$saved['info_img_src'], $saved['info_img_alt']]);
        $this->assertStringContainsString('info_img_src', json_encode($this->site->config(50)[0]['img']));
        ksort($source);
        $this->assertSame($source, $this->lexicon->read('ru', '2'));
    }

    public function testSectionWithoutPrefixCopiesMentionedKeys(): void
    {
        $this->site->page(2, 1, 7, [$this->section(['lexicon_prefix' => '', 'title' => 'free_key'])]);
        $this->lexicon->write('ru', '2', ['free_key' => 'Текст', 'info_rows_name' => 'Строка', 'other' => 'Чужое']);
        $this->field(['fieldName' => 'class_names', 'value' => 'css']);
        $saved = $this->lexicon->read('ru', '50');
        $this->assertSame(['Текст', 'Строка'], [$saved['free_key'], $saved['info_rows_name']]);
        $this->assertArrayNotHasKey('other', $saved);
    }

    public function testLexiconsOffKeepTextInConfig(): void
    {
        $this->lexiconsOff();
        $this->field();
        $this->assertSame('Новый', $this->site->config(50)[0]['title']);
        $this->assertSame([], $this->lexicon->read('ru', '50'));
    }

    public function testPageContextDecidesLanguageAndSource(): void
    {
        $this->site->contexts['shop'] = ['cultureKey' => 'en', 'mpc_static_block_page_id' => 10];
        $this->site->page(10, 0, 1, [$this->section(['subtitle' => 'shop'])], 'shop');
        $this->site->page(11, 10, 7, [$this->section(['is_static' => '1'])], 'shop');
        $this->site->page(50, 5, 7, '', 'shop');
        $this->lexicon->write('ru', '10', ['info_title' => 'Магазин']);
        $this->lexicon->write('en', '10', ['info_title' => 'Shop']);
        [$context, $config] = [$this->site->context, $this->site->config];

        $this->field(['value' => 'New']);

        $this->assertSame('shop', $this->site->config(50)[0]['subtitle']);
        $this->assertSame('New', $this->lexicon->read('en', '50')['info_title']);
        $this->assertSame('Магазин', $this->lexicon->read('ru', '50')['info_title']);
        $this->assertSame($context, $this->site->context);
        $this->assertSame($config, $this->site->config);
    }

    public function testCookieOfTheCallerIsIgnored(): void
    {
        $_COOKIE['mpc_lang'] = 'en';
        $this->site->_systemConfig += ['mpc_available_languages' => 'ru,en'];
        $this->site->_systemConfig['mpc_set_language_on_request'] = true;
        try {
            $this->field();
        } finally {
            unset($_COOKIE['mpc_lang']);
        }
        $this->assertSame('Новый', $this->lexicon->read('ru', '50')['info_title']);
        $this->assertSame('Type', $this->lexicon->read('en', '50')['info_title']);
    }

    public function testContextSettingsReturnAfterFailure(): void
    {
        [$context, $config] = [$this->site->context, $this->site->config];
        $this->site->contexts['shop'] = ['cultureKey' => 'en'];
        try {
            (new ContextSettings($this->site))->run('shop', function (): void {
                $this->assertSame('en', $this->site->getOption('cultureKey'));
                $this->assertSame('shop', $this->site->context->get('key'));
                throw new \LogicException('сбой');
            });
            $this->fail('исключение потеряно');
        } catch (\LogicException $e) {
            $this->assertSame([$context, $config], [$this->site->context, $this->site->config]);
        }
        $this->site->page(50, 5, 7, '', 'gone');
        $this->site->user = new class {
            public function get($name) { return $name === 'sudo'; }
            public function isAuthenticated($c): bool { return true; }
        };
        $this->assertSame(['context' => 'gone'], $this->assertRefused('context', fn() => $this->field())->params());
    }

    private function lexiconsOff(): void
    {
        $this->site->config['mpc_use_lexicons'] = $this->site->_systemConfig['mpc_use_lexicons'] = false;
    }
}
