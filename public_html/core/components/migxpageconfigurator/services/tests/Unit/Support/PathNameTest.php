<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Support\PathName;
use PHPUnit\Framework\TestCase;

/** Кириллица в начале имени не теряется при любой локали. */
class PathNameTest extends TestCase
{
    public function testBase(): void
    {
        $locale = setlocale(LC_CTYPE, '0');
        setlocale(LC_CTYPE, 'C');
        try {
            $this->assertSame('Фото 1.JPG', PathName::base('/a/b/Фото 1.JPG'));
            $this->assertSame('кухня', PathName::base('ru/кухня.inc.php', '.inc.php'));
            $this->assertSame('.inc.php', PathName::base('.inc.php', '.inc.php'));
            $this->assertSame('shell', PathName::base('..\\shell'));
            $this->assertSame('b', PathName::base('/a/b/'));
        } finally {
            setlocale(LC_CTYPE, $locale);
        }
    }

    public function testSplit(): void
    {
        $this->assertSame(['Фото.v2', 'JPG'], PathName::split('x/Фото.v2.JPG'));
        $this->assertSame(['имя', ''], PathName::split('имя'));
        $this->assertSame(['', 'htaccess'], PathName::split('.htaccess'));
    }

    public function testCulture(): void
    {
        foreach (['ru', 'pt-br', 'zh_CN', ' en '] as $ok) {
            $this->assertSame(trim($ok), PathName::culture($ok));
        }
        foreach (['', '..', '../ru', "ru\n../x", 'ru/../../x', 'логи', 'RU', '.orphan'] as $bad) {
            $this->assertSame('en', PathName::culture($bad, 'en'), $bad);
        }
    }
}
