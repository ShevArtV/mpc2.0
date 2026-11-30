<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Support\CutFingerprint;
use PHPUnit\Framework\TestCase;

/**
 * Отпечаток входов нарезки при сохранении ресурса (#2611-676): стабилен на тех же
 * данных, не зависит от порядка ключей, меняется от любого входа.
 */
class CutFingerprintTest extends TestCase
{
    private function inputs(): array
    {
        return [
            'schema' => CutFingerprint::SCHEMA,
            'code' => 'c1',
            'settings' => ['mpc_use_lexicons' => '1', 'mpc_theme' => ''],
            'file' => ['page.tpl', sha1('<html>')],
            'files' => ['sections/hero.tpl' => 'aa', 'sections/foot.tpl' => 'bb'],
            'resource' => ['id' => 5, 'template' => 3, 'parent' => 2, 'alias' => 'a', 'config' => 'h1'],
            'type' => [['pagetitle' => 'T'], ['file_name' => 'page.tpl'], ['7' => 'x']],
            'sbp' => ['8' => 'y'],
            'template' => [['description' => '@FILE sections/wrapper.tpl'], [1, 2]],
            'migx' => ['hero' => ['formtabs' => 'f']],
            'lexicons' => ['lexicon/ru/5.inc.php' => 'l1', 'lexicon/ru/3.inc.php' => 'l2'],
        ];
    }

    public function testStableAndSha1(): void
    {
        $a = CutFingerprint::compute($this->inputs());
        $this->assertSame($a, CutFingerprint::compute($this->inputs()));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $a);
    }

    public function testKeyOrderDoesNotMatter(): void
    {
        $in = $this->inputs();
        $shuffled = array_reverse($in, true);
        $shuffled['files'] = array_reverse($in['files'], true);
        $shuffled['resource'] = array_reverse($in['resource'], true);
        $this->assertSame(CutFingerprint::compute($in), CutFingerprint::compute($shuffled));
    }

    public function testListOrderMatters(): void
    {
        $in = $this->inputs();
        $other = $in;
        $other['template'][1] = [2, 1];
        $this->assertNotSame(CutFingerprint::compute($in), CutFingerprint::compute($other));
    }

    /** @dataProvider changes */
    public function testEachInputChangesFingerprint(callable $mutate): void
    {
        $in = $this->inputs();
        $changed = $mutate($in);
        $this->assertNotSame(CutFingerprint::compute($this->inputs()), CutFingerprint::compute($changed));
    }

    public function changes(): array
    {
        return [
            'code'         => [function ($i) { $i['code'] = 'c2'; return $i; }],
            'schema'       => [function ($i) { $i['schema']++; return $i; }],
            'setting'      => [function ($i) { $i['settings']['mpc_theme'] = 'dark'; return $i; }],
            'html file'    => [function ($i) { $i['file'][1] = sha1('<html>2'); return $i; }],
            'section file' => [function ($i) { $i['files']['sections/hero.tpl'] = 'zz'; return $i; }],
            'section gone' => [function ($i) { $i['files']['sections/hero.tpl'] = ''; return $i; }],
            'res config'   => [function ($i) { $i['resource']['config'] = 'h2'; return $i; }],
            'res template' => [function ($i) { $i['resource']['template'] = 4; return $i; }],
            'type field'   => [function ($i) { $i['type'][0]['pagetitle'] = 'U'; return $i; }],
            'type file'    => [function ($i) { $i['type'][1]['file_name'] = 'x.tpl'; return $i; }],
            'type tv'      => [function ($i) { $i['type'][2]['7'] = 'q'; return $i; }],
            'sbp tv'       => [function ($i) { $i['sbp']['8'] = 'q'; return $i; }],
            'template'     => [function ($i) { $i['template'][0]['description'] = ''; return $i; }],
            'migx'         => [function ($i) { $i['migx']['hero']['formtabs'] = 'g'; return $i; }],
            'lexicon'      => [function ($i) { $i['lexicons']['lexicon/ru/5.inc.php'] = 'l9'; return $i; }],
        ];
    }

    public function testMatches(): void
    {
        $fp = CutFingerprint::compute($this->inputs());
        $this->assertTrue(CutFingerprint::matches($fp, $fp));
        $this->assertFalse(CutFingerprint::matches('', ''));
        $this->assertFalse(CutFingerprint::matches('', $fp));
        $this->assertFalse(CutFingerprint::matches($fp, ''));
        $this->assertFalse(CutFingerprint::matches($fp, sha1('other')));
    }

    public function testStoreAndReadRoundTrip(): void
    {
        $dir = sys_get_temp_dir() . '/mpc_fp_' . uniqid() . '/';
        $this->assertFalse(CutFingerprint::write($dir, 5, 'abc'), 'без каталога не пишем и не создаём');
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertSame('', CutFingerprint::read(CutFingerprint::path($dir, 5)));

        mkdir($dir);
        $this->assertTrue(CutFingerprint::write($dir, 5, 'abc'));
        $this->assertSame('abc', CutFingerprint::read(CutFingerprint::path($dir, 5)));
        $this->assertSame('', CutFingerprint::read(CutFingerprint::path($dir, 6)));
        $this->assertFalse(CutFingerprint::write($dir, 5, ''));

        unlink(CutFingerprint::path($dir, 5));
        rmdir($dir);
    }

    public function testSectionAndTvNames(): void
    {
        $html = '<div data-mpc-section="hero"></div><div data-mpc-section=\'foot\' data-mpc-copy></div>'
            . '<div data-mpc-section="hero"></div><div data-mpc-section="../x"></div><i data-mpc-tv=" price "></i>';
        $this->assertSame(['hero', 'foot'], CutFingerprint::sectionNames($html));
        $this->assertSame(['price'], CutFingerprint::tvNames($html));
    }

    public function testTemplateHeader(): void
    {
        $this->assertTrue(CutFingerprint::hasTemplateHeader('<!--##{"templatename":"Page"}##--><div>'));
        $this->assertFalse(CutFingerprint::hasTemplateHeader('<div>'));
        $this->assertFalse(CutFingerprint::hasTemplateHeader('<!--##{"x":1}##-->'));
        $this->assertFalse(CutFingerprint::hasTemplateHeader('<!--##broken##-->'));
    }

    public function testFileHashes(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'mpcfp');
        file_put_contents($f, 'a');
        $h1 = CutFingerprint::fileHashes([$f, $f . '.none']);
        $this->assertSame(sha1('a'), $h1[$f]);
        $this->assertSame('', $h1[$f . '.none']);
        file_put_contents($f, 'b');
        $this->assertNotSame($h1[$f], CutFingerprint::fileHashes([$f])[$f]);
        unlink($f);
    }
}
