<?php

namespace MpcTests\Unit\Support;

/** Имя нового ключа, тип поля и файл шаблона: новый ключ обязан совпасть с тем, что заводит нарезка. */
class ResourceWriteKeyTest extends ResourceWriteCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $table = static fn(string $name, string $config): array => ['field' => $name, 'inputTVtype' => 'migx', 'configs' => $config];
        $media = [$table('img', 'image'), $table('picture', 'picture'), $table('video', 'video'), $table('audio', 'audio')];
        $this->site->schemas['image'] = [['fields' => $this->fields(['src', 'alt', 'title', 'width'])]];
        $this->site->schemas['picture'] = [['fields' => [$table('img', 'image'), $table('sources', 'picture_sources')]]];
        $this->site->schemas['picture_sources'] = [['fields' => $this->fields(['srcset', 'media'])]];
        $this->site->schemas['sources'] = [['fields' => $this->fields(['src', 'type'])]];
        $this->site->schemas['video'] = [['fields' => array_merge($this->fields(['src', 'poster']), [$table('sources', 'sources')])]];
        $this->site->schemas['audio'] = [['fields' => array_merge($this->fields(['src', 'controls']), [$table('sources', 'sources')])]];
        $typed = [['field' => 'photo', 'inputTVtype' => 'Image'], ['field' => 'count', 'inputTVtype' => 'Number'], ['field' => 'note', 'inputTVtype' => 'text']];
        $this->site->schemas['cards'] = [['fields' => array_merge($this->fields(['name']), $typed, [$table('cards', 'cards')], $media)]];
        $this->site->schemas['info'][1]['fields'] = json_encode(array_merge($this->fields(['title']), [$table('cards', 'cards')], $media));
        $this->site->page(2, 1, 7, [$this->section(['cards' => '', 'picture' => '', 'video' => '', 'audio' => ''])]);
        $this->set('mpc_translated_content', 'text,image,video,audio,poster');
    }

    private function set(string $key, string $value): void
    {
        $this->site->config[$key] = $this->site->_systemConfig[$key] = $value;
    }

    /** @return mixed то, что лежит в секции по пути */
    private function stored(string $path)
    {
        $value = $this->site->config(50)[0];
        foreach (explode('.', $path) as $step) {
            $value = (is_string($value) ? json_decode($value, true) : $value)[$step];
        }
        return $value;
    }

    private function words(): array
    {
        return $this->lexicon->read('ru', '50');
    }

    /** @dataProvider keys */
    public function testNewKeyIsTheOneTheCutterGives(string $field, array $value, array $keys): void
    {
        $this->field(['fieldName' => $field, 'value' => $value]);
        foreach ($keys as $path => $key) {
            $this->assertSame($key, $this->stored($field . '.' . $path), $path);
            $this->assertArrayHasKey($key, $this->words());
        }
    }

    public function keys(): array
    {
        $img = ['src' => 'a.jpg', 'alt' => 'А', 'title' => 'Т'];
        $picture = ['img' => [$img], 'sources' => [['srcset' => '1.jpg'], ['srcset' => '2.jpg']]];
        $video = ['src' => 'v.mp4', 'poster' => 'p.jpg', 'sources' => [['src' => '1.mp4'], ['src' => '2.mp4']]];
        $row = ['name' => 'Имя', 'img' => [$img], 'picture' => [$picture], 'video' => [$video]];
        return [
            'картинка' => ['img', [$img, $img], [
                '0.src' => 'info_img', '0.alt' => 'info_img_alt', '0.title' => 'info_img_title', '1.src' => 'info_img_1_src_1',
            ]],
            'picture' => ['picture', [$picture], [
                '0.img.0.src' => 'info_picture', '0.img.0.alt' => 'info_picture_alt',
                '0.sources.0.srcset' => 'info_picture_source', '0.sources.1.srcset' => 'info_picture_source_1',
            ]],
            'видео' => ['video', [$video], [
                '0.src' => 'info_video', '0.poster' => 'info_video_poster',
                '0.sources.0.src' => 'info_video_source', '0.sources.1.src' => 'info_video_source_1',
            ]],
            'аудио' => ['audio', [['src' => 'a.mp3', 'controls' => '1', 'sources' => [['src' => '1.mp3']]]], [
                '0.src' => 'info_audio', '0.sources.0.src' => 'info_audio_source',
            ]],
            'строки таблицы' => ['cards', [$row, $row], [
                '0.name' => 'info_cards_name', '1.name' => 'info_cards_1_name_1',
                '0.img.0.src' => 'info_cards_img', '1.img.0.src' => 'info_cards_1_img_1', '1.img.0.alt' => 'info_cards_1_img_alt_1',
                '0.picture.0.img.0.src' => 'info_cards_picture', '0.picture.0.sources.0.srcset' => 'info_cards_picture_source',
                '0.video.0.sources.0.src' => 'info_cards_video_source',
            ]],
        ];
    }

    /** @dataProvider exclusions */
    public function testExclusionWorksByTheCutterName(string $rule, string $field, array $value, string $path): void
    {
        file_put_contents($this->core . 'exclude.php', "<?php\n\$excludeLexiconFields = ['$rule'];");
        $this->set('mpc_exclude_lexicons_filename', 'exclude.php');
        $this->field(['fieldName' => $field, 'value' => [$value]]);
        $this->assertSame('x.jpg', $this->stored($field . '.0.' . $path));
    }

    public function exclusions(): array
    {
        $video = ['src' => 'v', 'poster' => 'x.jpg', 'sources' => [['src' => 'x.jpg']]];
        return [
            'poster' => ['video_poster', 'video', $video, 'poster'],
            'poster в строке' => ['cards_video_poster', 'cards', ['video' => [$video]], 'video.0.poster'],
            'источник видео' => ['video_source', 'video', $video, 'sources.0.src'],
            'источник видео в строке' => ['cards_video_source', 'cards', ['video' => [$video]], 'video.0.sources.0.src'],
            'источник picture в строке' => ['picture_source', 'cards', ['picture' => [['img' => '', 'sources' => [['srcset' => 'x.jpg']]]]], 'picture.0.sources.0.srcset'],
        ];
    }

    /** Строки переставили и добавили новую: её текст не должен затереть текст строки, пришедшей с ключом. */
    public function testSentKeyIsNotOverwrittenByANewRow(): void
    {
        $this->field(['fieldName' => 'cards', 'value' => [['name' => 'Первая'], ['name' => 'Вторая']]]);
        $this->field(['fieldName' => 'cards', 'value' => [['name' => 'info_cards_1_name_1'], ['name' => 'Третья'], ['name' => 'info_cards_name']]]);
        $shown = array_map(fn(int $i): string => $this->words()[$this->stored("cards.$i.name")], [0, 1, 2]);
        $this->assertSame(['Вторая', 'Третья', 'Первая'], $shown);
    }

    /** Ключ, занятый присланной строкой, дополняется, а не заменяется. */
    public function testBusyKeyIsExtended(): void
    {
        $this->field(['fieldName' => 'cards', 'value' => [['name' => 'Первая'], ['name' => 'Вторая']]]);
        $this->field(['fieldName' => 'cards', 'value' => [['name' => 'info_cards_1_name_1'], ['name' => 'Третья']]]);
        $this->assertSame('info_cards_1_name_1_1', $this->stored('cards.1.name'));
    }

    /** Подпись рядом с `controls` — обычный текст: без `src` запись не аудио. */
    public function testRecordWithoutSourceIsNotMedia(): void
    {
        $this->site->schemas['cards'][0]['fields'] = $this->fields(['controls', 'caption']);
        $this->field(['fieldName' => 'cards', 'value' => [['controls' => '1', 'caption' => 'Подпись']]]);
        $this->assertSame('info_cards_caption', $this->stored('cards.0.caption'));
    }

    /** Поле ищется в своей секции, а не в первой на странице. */
    public function testSecondSectionUsesItsOwnPrefix(): void
    {
        $this->site->page(50, 2, 7, [
            $this->section(['MIGX_formname' => 'first', 'section_name' => 'first', 'lexicon_prefix' => 'first']),
            $this->section(['cards' => '']),
        ]);
        $this->field(['fieldName' => 'cards', 'value' => [['name' => 'Имя']]]);
        $this->assertArrayHasKey('info_cards_name', $this->words());
    }

    public function testDictionaryFailureInANewKeyIsRefused(): void
    {
        $this->site->page(50, 5, 7, [$this->section(['cards' => ''])]);
        $this->lexicon->write('ru', '50', ['info_title' => 'Свой']);
        chmod($this->core . 'lexicon/ru', 0555);
        try {
            $this->assertRefused('storage', fn() => $this->field(['fieldName' => 'cards', 'value' => [['name' => 'Имя']]]));
        } finally {
            chmod($this->core . 'lexicon/ru', 0755);
        }
    }

    public function testNestedRowsKeepTheSentKeys(): void
    {
        $rows = static fn(array $names): array => [['name' => 'Г', 'cards' => array_map(static fn(string $name): array => ['name' => $name], $names)]];
        $this->field(['fieldName' => 'cards', 'value' => $rows(['Первая', 'Вторая'])]);
        [$first, $second] = [$this->stored('cards.0.cards.0.name'), $this->stored('cards.0.cards.1.name')];
        $this->field(['fieldName' => 'cards', 'value' => $rows([$second, 'Третья', $first])]);
        $shown = array_map(fn(int $i): string => $this->words()[$this->stored("cards.0.cards.$i.name")], [0, 1, 2]);
        $this->assertSame(['Вторая', 'Третья', 'Первая'], $shown);
    }

    public function testEmptyAndNumberCellsStayAsSent(): void
    {
        $before = $this->words();
        $this->field(['fieldName' => 'cards', 'value' => [['name' => '', 'note' => 5]]]);
        $this->assertSame(['', 5], [$this->stored('cards.0.name'), $this->stored('cards.0.note')]);
        $this->assertSame([], array_diff_key($this->words(), $before, $this->lexicon->read('ru', '2')));
    }

    public function testJsonStringStaysAString(): void
    {
        $this->field(['fieldName' => 'cards', 'value' => [['name' => 'Имя', 'img' => '[{"src":"a.jpg"}]']]]);
        $this->assertSame('[{"src":"info_cards_img"}]', $this->stored('cards.0.img'));
    }

    /** @dataProvider types */
    public function testFieldTypeDecidesWithoutATemplate(string $translated, string $field, bool $dictionary): void
    {
        $this->set('mpc_translated_content', $translated);
        $this->field(['fieldName' => 'cards', 'value' => [[$field => '7']]]);
        $this->assertSame($dictionary ? 'info_cards_' . $field : '7', $this->stored('cards.0.' . $field));
    }

    public function types(): array
    {
        return [
            'картинка при текстах' => ['text', 'photo', false], 'картинка при картинках' => ['image', 'photo', true],
            'число' => ['text', 'count', false], 'текст' => ['text', 'note', true], 'текст при картинках' => ['image', 'note', false],
        ];
    }

    /** @dataProvider files */
    public function testTemplateFileIsFound(string $root, ?string $file): void
    {
        mkdir($this->core . 'elements/sections', 0755, true);
        $this->set('core_path', $this->core);
        $this->set('pdotools_elements_path', str_replace('%core%', $this->core, $root));
        file_put_contents($this->core . 'elements/sections/info.tpl', '{$item1.name} ##$item1.count | lexicon} {$item1.photo | lexicon}');
        $page = $this->site->config(2);
        // Имя формы ведёт к тому же файлу, только когда своего имени файла нет.
        $page[0]['MIGX_formname'] = $file === '' ? 'Info' : 'other';
        $this->site->schemas['Info'] = $this->site->schemas['other'] = $this->site->schemas['info'];
        $page[0]['file_name'] = $file === null ? null : str_replace('%core%', $this->core, $file);
        $this->site->page(2, 1, 7, $page);
        $this->set('mpc_translated_content', 'text');
        $this->field(['fieldName' => 'cards', 'value' => [['name' => 'Как есть', 'count' => '7', 'photo' => 'a.jpg']]]);
        $this->assertSame(['Как есть', 'info_cards_count', 'info_cards_photo'], array_map(fn(string $f) => $this->stored('cards.0.' . $f), ['name', 'count', 'photo']));
    }

    public function files(): array
    {
        return [
            'путь от каталога элементов' => ['%core%elements/', 'sections/info.tpl'],
            'пробелы и слеш' => ['%core%elements/', ' /sections/info.tpl '],
            'обратные слеши' => ['%core%elements/', 'sections\\info.tpl'],
            'полный путь' => ['%core%elements/', '%core%elements/sections/info.tpl'],
            'подстановка в настройке' => ['{core_path}elements/', 'sections/info.tpl'],
            'имя файла не задано' => ['%core%elements/', ''],
        ];
    }
}
