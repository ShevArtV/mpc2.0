<?php

namespace MpcTests\Unit\Support;

/** Что из картинки, видео и ссылки уходит в словарь, решает вывод в шаблоне, а не имя поля. */
class ResourceWriteMediaTest extends ResourceWriteCase
{
    private const IMG = ['src', 'alt', 'width', 'height', 'title'];

    protected function setUp(): void
    {
        parent::setUp();
        $table = static fn(string $name, string $config): array => ['field' => $name, 'inputTVtype' => 'migx', 'configs' => $config];
        $media = [$table('img', 'image'), $table('picture', 'picture'), $table('video', 'video'), $table('audio', 'audio')];
        $this->site->schemas['image'] = [['fields' => $this->fields(self::IMG)]];
        $this->site->schemas['picture'] = [['fields' => array_merge([$table('img', 'image'), $table('sources', 'picture_sources')], $this->fields(['preview']))]];
        $this->site->schemas['picture_sources'] = [['fields' => $this->fields(['srcset', 'type', 'media', 'sizes', 'width', 'height'])]];
        $this->site->schemas['sources'] = [['fields' => $this->fields(['src', 'type', 'media'])]];
        $player = ['src', 'autoplay', 'controls', 'loop', 'muted', 'preload', 'title'];
        $this->site->schemas['video'] = [['fields' => array_merge($this->fields(array_merge($player, ['poster', 'width', 'height'])), [$table('sources', 'sources')])]];
        $this->site->schemas['audio'] = [['fields' => array_merge($this->fields($player), [$table('sources', 'sources')])]];
        $this->site->schemas['cards'] = [['fields' => array_merge($this->fields(['name', 'link', 'kind']), $media)]];
        $this->site->schemas['info'][1]['fields'] = json_encode(array_merge($this->fields(['title', 'link']), [$table('cards', 'cards')], $media));

        $image = json_encode([array_fill_keys(self::IMG, '')]);
        $sources = [['srcset' => '', 'media' => '', 'width' => '', 'src' => '']];
        $record = [
            'img' => $image,
            'picture' => json_encode([['img' => $image, 'sources' => [array_diff_key($sources[0], ['src' => 1])]]]),
            'video' => json_encode([['src' => '', 'poster' => '', 'width' => '', 'title' => '', 'autoplay' => '', 'sources' => [['src' => '', 'type' => '']]]]),
            'audio' => json_encode([['src' => '', 'title' => '', 'autoplay' => '', 'sources' => [['src' => '', 'type' => '']]]]),
        ];
        $row = ['name' => '', 'link' => '', 'kind' => ''] + $record;
        $this->site->page(2, 1, 7, [$this->section($record + ['link' => '', 'cards' => json_encode([$row, $row])])]);
    }

    private function translate(string $types): void
    {
        $this->site->config['mpc_translated_content'] = $this->site->_systemConfig['mpc_translated_content'] = $types;
    }

    /** Записать лист и вернуть то, что легло в секцию. */
    private function leaf(string $path, string $value = 'v.jpg'): string
    {
        $names = explode('.', $path);
        $leaf = array_pop($names);
        $steps = array_map(static fn(string $name): array => ['field' => $name, 'idx' => 0], $names);
        $address = count($steps) === 1 ? ['parentField' => $names[0], 'idx' => 0] : ['path' => $steps];
        $this->field(($steps ? $address : []) + ['fieldName' => $leaf, 'value' => $value]);
        $row = $this->site->config(50)[0];
        foreach ($names as $name) {
            $row = (is_string($row[$name]) ? json_decode($row[$name], true) : $row[$name])[0];
        }
        return $row[$leaf];
    }

    private function assertLeaf(bool $dictionary, string $path): void
    {
        $stored = $this->leaf($path);
        $words = $this->lexicon->read('ru', '50');
        if ($dictionary) {
            $this->assertSame('v.jpg', $words[$stored] ?? null, $path . ' должен лечь в словарь');
        } else {
            $this->assertSame('v.jpg', $stored, $path . ' должен лечь в секцию как есть');
            $this->assertNotContains('v.jpg', $words, $path);
        }
    }

    /** @dataProvider leaves */
    public function testLeafFollowsTheTemplate(string $types, array $dictionary, array $plain): void
    {
        foreach ([true => $dictionary, false => $plain] as $through => $paths) {
            foreach ($paths as $path) {
                foreach (['', 'cards.'] as $where) {
                    $this->setUp();
                    $this->translate($types);
                    $this->assertLeaf((bool)$through, $where . $path);
                }
            }
        }
    }

    public function leaves(): array
    {
        $always = ['img.width', 'img.height', 'picture.img.width', 'picture.sources.media', 'picture.sources.width', 'video.width', 'video.autoplay', 'video.sources.type', 'audio.autoplay'];
        $texts = ['img.alt', 'img.title', 'picture.img.alt', 'video.title', 'audio.title'];
        $images = ['img.src', 'picture.img.src', 'picture.sources.srcset'];
        $video = ['video.src', 'video.sources.src'];
        $audio = ['audio.src', 'audio.sources.src'];
        return [
            'text' => ['text', $texts, array_merge($always, $images, $video, $audio, ['video.poster'])],
            'text,contact' => ['text,contact', $texts, array_merge($always, $images)],
            'text,image' => ['text,image', array_merge($texts, $images), array_merge($always, $video, $audio, ['video.poster'])],
            'video,poster' => ['video,poster', array_merge($video, ['video.poster']), array_merge($always, $texts, $images, $audio)],
            'audio' => ['audio', $audio, array_merge($always, $texts, $images, $video)],
        ];
    }

    public function testExcludedMediaStaysPlain(): void
    {
        file_put_contents($this->core . 'exclude.php', "<?php\n\$excludeLexiconFields = ['cards_img', 'picture_source', 'info_video_title'];");
        $this->site->config['mpc_exclude_lexicons_filename'] = $this->site->_systemConfig['mpc_exclude_lexicons_filename'] = 'exclude.php';
        foreach (['cards.img.src', 'picture.sources.srcset', 'video.title'] as $path) {
            $this->assertLeaf(false, $path);
        }
        $this->assertLeaf(true, 'img.src');
    }

    public function testExistingKeyIsWrittenToTheDictionary(): void
    {
        $this->translate('text');
        $this->site->page(2, 1, 7, [$this->section(['img' => '[{"src":"info_img","alt":"","width":"5"}]'])]);
        $this->lexicon->write('ru', '2', ['info_img' => 'old.jpg']);
        $this->assertSame('info_img', $this->leaf('img.src'));
        $this->assertSame('v.jpg', $this->lexicon->read('ru', '50')['info_img']);
        $this->assertSame('old.jpg', $this->lexicon->read('ru', '2')['info_img']);
    }

    /** @dataProvider records */
    public function testWholeRecord(string $types, string $field, array $value, array $plain): void
    {
        $this->translate($types);
        $this->field(['fieldName' => $field, 'value' => [$value]]);
        $stored = $this->site->config(50)[0][$field];
        $words = $this->lexicon->read('ru', '50');
        $flat = [];
        $rows = is_string($stored) ? json_decode($stored, true) : $stored;
        array_walk_recursive($rows, static function ($cell) use (&$flat): void {
            $inner = is_string($cell) ? json_decode($cell, true) : null;
            is_array($inner) ? array_walk_recursive($inner, static function ($leaf) use (&$flat): void { $flat[] = $leaf; }) : $flat[] = $cell;
        });
        foreach ($flat as $cell) {
            $this->assertSame(in_array($words[$cell] ?? $cell, $plain, true), !isset($words[$cell]), (string)$cell);
        }
        $shown = array_map(static fn($cell) => $words[$cell] ?? $cell, $flat);
        $this->assertSame([], array_diff($plain, $shown));
    }

    public function records(): array
    {
        $img = ['src' => 'a.jpg', 'alt' => 'Подпись', 'width' => '640'];
        $picture = ['img' => [$img], 'sources' => [['srcset' => 's.jpg', 'media' => 'm']]];
        $video = ['src' => 'v.mp4', 'poster' => 'p.jpg', 'title' => 'Ролик', 'width' => '9', 'sources' => [['src' => 's.mp4', 'type' => 't']]];
        return [
            'img, text' => ['text', 'img', $img, ['a.jpg', '640']],
            'img, text,image' => ['text,image', 'img', $img, ['640']],
            'picture, text' => ['text', 'picture', $picture, ['a.jpg', '640', 's.jpg', 'm']],
            'picture, text,image' => ['text,image', 'picture', $picture, ['640', 'm']],
            'video, text' => ['text', 'video', $video, ['v.mp4', 'p.jpg', '9', 's.mp4', 't']],
            'video, text,video' => ['text,video', 'video', $video, ['p.jpg', '9', 't']],
            'video без источников' => ['text,video,poster', 'video', array_diff_key($video, ['sources' => 1]), ['9']],
            'audio, text' => ['text', 'audio', ['src' => 'v.mp3', 'title' => 'Трек', 'autoplay' => '1'], ['v.mp3', '1']],
        ];
    }

    /** @dataProvider templates */
    public function testRowFieldFollowsTheSectionTemplate(string $html, string $path, bool $dictionary): void
    {
        mkdir($this->core . 'elements/sections', 0755, true);
        $this->site->config['pdotools_elements_path'] = $this->site->_systemConfig['pdotools_elements_path'] = $this->core . 'elements/';
        file_put_contents($this->core . 'elements/sections/info.tpl', $html);
        $page = $this->site->config(2);
        $page[0]['file_name'] = 'sections/info.tpl';
        $this->site->page(2, 1, 7, $page);
        $this->assertLeaf($dictionary, $path);
    }

    public function templates(): array
    {
        return [
            'ссылка' => ['<a href="{$item1.link}">##\'{$item1.name}\' | lexicon}</a>', 'cards.link', false],
            'текст рядом со ссылкой' => ['<a href="{$item1.link}">##\'{$item1.name}\' | lexicon}</a>', 'cards.name', true],
            'номер страницы' => ['<a href="{$item1.link | url}">', 'cards.link', false],
            'статическая секция' => ['<a href="##$item1.link}">', 'cards.link', false],
            'отложенный словарь' => ['##$item1.name | lexicon}', 'cards.name', true],
            'словарь после другого модификатора' => ['{$item1.name | trim | lexicon}', 'cards.name', true],
            'и так и так' => ['<b title="{$item1.name}">##\'{$item1.name}\' | lexicon}</b>', 'cards.name', true],
            'выбор из списка' => ['##\'info_kind_{$item1.kind}\' | lexicon}', 'cards.kind', false],
            'выбор из списка, статическая' => ['##\'info_kind_\' ~ $item1.kind | lexicon}', 'cards.kind', false],
            'несколько из списка' => ['{set $mpcItems = $item1.kind | split: \'||\'}', 'cards.kind', false],
            'только условие' => ['{if $item1.name}да{/if}', 'cards.name', true],
            'похожее имя' => ['{$item1.link_text}{$item1.links}', 'cards.link', true],
            'другой уровень' => ['{$link}', 'cards.link', true],
            'ссылка секции' => ['<a href="{$link}">', 'link', false],
            'в шаблоне нет' => ['<p></p>', 'cards.link', true],
        ];
    }

    public function testMissingTemplateKeepsTheUsualRule(): void
    {
        $this->assertLeaf(true, 'cards.link');
    }

    public function testTwoAddressesAreRefused(): void
    {
        $path = [['field' => 'cards', 'idx' => 1]];
        foreach ([['parentField' => 'cards', 'idx' => 0], ['parentField' => 'cards'], ['idx' => '0']] as $extra) {
            $this->assertRefused('two_addresses', fn() => $this->field(['path' => $path, 'fieldName' => 'name'] + $extra));
        }
        $this->field(['path' => $path, 'fieldName' => 'name', 'parentField' => '', 'idx' => null]);
        $this->assertNotSame('', json_decode($this->site->config(50)[0]['cards'], true)[1]['name']);
    }
}
