<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Support\Texts;
use PHPUnit\Framework\TestCase;

class TextsTest extends TestCase
{
    protected function tearDown(): void
    {
        $property = new \ReflectionProperty(Texts::class, 'translate');
        $property->setAccessible(true);
        $property->setValue(null, null);
    }

    private function root(): string
    {
        $src = dirname((new \ReflectionClass(Texts::class))->getFileName(), 3);
        return is_dir(dirname($src) . '/lexicon') ? dirname($src) : dirname($src, 2);
    }

    private function dictionary(string $lang): array
    {
        $_lang = [];
        include $this->root() . "/lexicon/$lang/default.inc.php";
        return $_lang;
    }

    public function testReasonIsTranslatedByModx(): void
    {
        $modx = new class {
            public $lexicon;
            public function __construct()
            {
                $this->lexicon = new class {
                    public array $topics = [];
                    public function load(string $topic): void
                    {
                        $this->topics[] = $topic;
                    }
                };
            }
            public function lexicon(string $key, array $params): ?string
            {
                if ($key === 'empty') {
                    return null;
                }
                return $key === 'known' ? 'text ' . $params['n'] : $key;
            }
        };
        Texts::useModx($modx);
        $this->assertSame('text 5', Texts::get('known', ['n' => 5]));
        $this->assertSame(['migxpageconfigurator:default'], $modx->lexicon->topics);
        $rejected = Texts::get('mpc_book_rejected', ['reason' => 'причина']);
        $this->assertStringContainsString('причина', $rejected);
        $this->assertStringNotContainsString(']]', $rejected);
        $this->assertSame('empty', Texts::get('empty'));
        $modx->lexicon = null;
        $this->assertSame('нет такого', Texts::get('нет такого'));
    }

    /** Запуск пакета подключает словарь MODX: отказы идут на языке админки. */
    public function testPackageStartConnectsTexts(): void
    {
        $modx = new class extends \modX {
            public $lexicon;
            public $config = [];
            public function __construct()
            {
                parent::__construct();
                $this->lexicon = new class {
                    public function load(string $topic): void {}
                };
            }
            public function lexicon($key, $params = [])
            {
                return 'admin ' . $key;
            }
            public function getService(...$args)
            {
                return null;
            }
        };
        new \MpcServices\Mpc($modx);
        $this->assertSame('admin known', Texts::get('known'));
    }

    /** Каждый отказ из кода есть в обоих словарях, с одинаковыми подстановками. */
    public function testEveryReasonIsInBothDictionaries(): void
    {
        [$ru, $en] = [$this->dictionary('ru'), $this->dictionary('en')];
        $used = ['mpc_book_rejected'];
        $src  = dirname((new \ReflectionClass(Texts::class))->getFileName(), 3);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all('/(?:WorkbookLimits|self)::fail\(\s*\'(\w+)\'/', (string)file_get_contents((string)$file), $m);
            foreach ($m[1] as $reason) {
                $used[] = 'mpc_book_' . $reason;
            }
        }
        $this->assertGreaterThan(20, count(array_unique($used)));
        foreach (array_unique($used) as $key) {
            $this->assertArrayHasKey($key, $ru);
            $this->assertArrayHasKey($key, $en);
            preg_match_all('/\[\[\+\w+\]\]/', $ru[$key], $a);
            preg_match_all('/\[\[\+\w+\]\]/', $en[$key], $b);
            sort($a[0]);
            sort($b[0]);
            $this->assertSame($a[0], $b[0], $key);
            $this->assertDoesNotMatchRegularExpression('/[а-яё]/iu', $en[$key], $key);
        }
    }
}
