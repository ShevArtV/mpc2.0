<?php

namespace MpcTests\Unit;

use PHPUnit\Framework\TestCase;

/** Без pThumb картинка выводится в исходном размере, а не пропадает. */
class ThumbSnippetTest extends TestCase
{
    public function testImageSurvivesWithoutThumbPackage(): void
    {
        if (!defined('MODX_BASE_PATH')) {
            define('MODX_BASE_PATH', sys_get_temp_dir() . '/');
        }
        $modx = new class {
            public int $snippets = 0;
            public function getOption($key, $options, $default) { return $options[$key] ?? $default; }
            public function getCount($class, $criteria) { return $this->snippets; }
            public function runSnippet($name, $properties) { return $this->snippets ? 'thumb.jpg' : ''; }
        };
        $file  = tempnam(MODX_BASE_PATH, 'thumb');
        $input = '/' . basename($file);
        $run   = static function (string $input) use ($modx) {
            $scriptProperties = ['input' => $input];
            return include dirname(__DIR__, 3) . '/elements/snippets/snippet.mpcthumb.php';
        };
        $this->assertSame($input, $run($input));
        $modx->snippets = 1;
        $this->assertSame('thumb.jpg', $run($input));
        $this->assertSame('/no.jpg', $run('/no.jpg'));
        $this->assertSame('', $run(''));
        unlink($file);
    }
}
