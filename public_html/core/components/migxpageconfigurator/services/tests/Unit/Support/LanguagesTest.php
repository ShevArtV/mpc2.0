<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Support\Languages;
use PHPUnit\Framework\TestCase;

class LanguagesTest extends TestCase
{
    public function testOnlyLanguageCodesAreAccepted(): void
    {
        $this->assertSame(['ru', 'de', 'en'], Languages::select('en, ../../cache, ru,de,ru,', '/nowhere/', 'ru'));
        $this->assertSame([], Languages::select('../x', '/nowhere/', 'ru'));
        $this->assertSame('ru', Languages::byDefault('../x'));
        $this->assertSame('en', Languages::byDefault('en'));
    }

    public function testDictionaryDirectoriesAreUsedWithoutRequest(): void
    {
        $base = sys_get_temp_dir() . '/mpc_lang_' . bin2hex(random_bytes(4)) . '/';
        foreach (['', 'de', 'en', 'ru', 'не язык'] as $dir) {
            mkdir($base . $dir);
        }
        try {
            $this->assertSame(['en', 'de', 'ru'], Languages::select('', $base, 'en'));
            $this->assertSame(['en', 'de', 'ru'], Languages::select(' ', $base, 'en'));
        } finally {
            array_map('rmdir', array_merge(glob($base . '*'), [$base]));
        }
    }

    /** Язык из запроса становится каталогом: каждый процессор берёт его только через проверку. */
    public function testEveryProcessorChecksLanguages(): void
    {
        $dir = dirname((new \ReflectionClass(Languages::class))->getFileName(), 4) . '/processors/lexicons/';
        $dir = is_dir($dir) ? $dir : dirname($dir, 3) . '/processors/lexicons/';
        $checked = 0;
        foreach (glob($dir . '*.php') as $file) {
            $code = file_get_contents($file);
            if (preg_match_all('/getProperty\(\s*\'(languages|lang|language)\'/', $code, $all)) {
                $checked++;
                $this->assertMatchesRegularExpression('/Languages::|PathName::culture/', $code, basename($file));
                $this->assertSame(
                    preg_match_all('/getProperty\(\s*\'languages\'/', $code),
                    preg_match_all('/Languages::select\(\(string\)\$this->getProperty\(\'languages\'/', $code),
                    basename($file) . ': список языков берётся только через проверку'
                );
            }
        }
        $this->assertGreaterThanOrEqual(3, $checked);
    }
}
