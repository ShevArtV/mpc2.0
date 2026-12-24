<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\CutSkipGuard;
use MpcServices\Handlers\Grabber;
use PHPUnit\Framework\TestCase;

class CutSkipGuardTest extends TestCase
{
    /** Правка словаря страницы с кириллическим именем меняет отпечаток при любой локали. */
    public function testCyrillicLexiconChangesFingerprint(): void
    {
        $locale = setlocale(LC_CTYPE, '0');
        setlocale(LC_CTYPE, 'C');
        $base = sys_get_temp_dir() . '/mpc_skip_' . bin2hex(random_bytes(4)) . '/';
        mkdir($base);
        $file  = $base . 'каталог.inc.php';
        $guard = (new \ReflectionClass(CutSkipGuard::class))->newInstanceWithoutConstructor();
        $mpc   = (new \ReflectionClass(\MpcServices\Mpc::class))->newInstanceWithoutConstructor();
        $mpc->grabber = new class extends Grabber {
            public function __construct()
            {
                $this->properties = ['corePath' => ''];
            }

            public function getResourceIdentifierById(int $id): string
            {
                return $id === 1 ? 'каталог' : 'type';
            }
        };
        $property = new \ReflectionProperty(CutSkipGuard::class, 'Mpc');
        $property->setAccessible(true);
        $property->setValue($guard, $mpc);
        $hashes = new \ReflectionMethod(CutSkipGuard::class, 'lexiconHashes');
        $hashes->setAccessible(true);
        $read = static fn(): array => $hashes->invoke($guard, 1, 2, [
            'useLexicons' => 1, 'basePathToLexiconFile' => $base, 'staticBlocksPageLexiconFilename' => 'static',
        ]);
        try {
            file_put_contents($file, '<?php // 1');
            $before = $read();
            file_put_contents($file, '<?php // 2');
            $this->assertArrayHasKey($file, $before);
            $this->assertNotSame($before, $read());
        } finally {
            setlocale(LC_CTYPE, $locale);
            unlink($file);
            rmdir($base);
        }
    }

    /** Отпечаток переезжает вместе с сайтом: путь внутри core относительный, вне его — как есть. */
    public function testFingerprintDoesNotDependOnSitePath(): void
    {
        $guard = (new \ReflectionClass(CutSkipGuard::class))->newInstanceWithoutConstructor();
        $mpc   = (new \ReflectionClass(\MpcServices\Mpc::class))->newInstanceWithoutConstructor();
        $mpc->grabber = new class extends Grabber {
            public function __construct()
            {
                $this->properties = ['corePath' => '/site/core/'];
            }
        };
        $property = new \ReflectionProperty(CutSkipGuard::class, 'Mpc');
        $property->setAccessible(true);
        $property->setValue($guard, $mpc);
        $relative = new \ReflectionMethod(CutSkipGuard::class, 'relative');
        $relative->setAccessible(true);
        $this->assertSame(
            ['elements/a.tpl' => '1', '/other/site/core/b.tpl' => '2'],
            $relative->invoke($guard, ['/site/core/elements/a.tpl' => '1', '/other/site/core/b.tpl' => '2'])
        );
    }
}
