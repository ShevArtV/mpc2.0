<?php

namespace MpcTests\Unit;

use MpcServices\Plugins\pdoToolsOnFenomInit;
use PHPUnit\Framework\TestCase;

/** Модификатор lexicon понимает оба порядка аргументов: свой (ключ, язык, параметры) и pdoTools (ключ, параметры, язык). */
class LexiconModifierTest extends TestCase
{
    /** @return array{0: mixed, 1: array} результат модификатора и аргументы, дошедшие до $modx->lexicon() */
    private function call(array $args): array
    {
        $modx = new class extends \modX {
            public array $got = [];

            public function __construct()
            {
            }

            public function getOption($key, $options = null, $default = null, $skipEmpty = false)
            {
                return $key === 'cultureKey' ? 'ru' : '';
            }

            public function lexicon($key, $params = [], $language = '')
            {
                $this->got = [$key, $params, $language];
                return $key === 'missing' ? $key : 'текст';
            }
        };
        $class  = new \ReflectionClass(pdoToolsOnFenomInit::class);
        $plugin = $class->newInstanceWithoutConstructor();
        $prop   = $class->getProperty('modx');
        $prop->setAccessible(true);
        $prop->setValue($plugin, $modx);
        $method = $class->getMethod('lexicon');
        $method->setAccessible(true);
        return [$method->invoke($plugin, $args), $modx->got];
    }

    public function testKeyOnlyUsesSiteLanguage(): void
    {
        $this->assertSame(['текст', ['k', [], 'ru']], $this->call(['k']));
    }

    public function testOwnOrder(): void
    {
        $this->assertSame(['текст', ['k', [], 'en']], $this->call(['k', 'en']));
        $this->assertSame(['текст', ['k', ['num' => 5], 'en']], $this->call(['k', 'en', ['num' => 5]]));
        $this->assertSame(['текст', ['k', ['num' => 5], 'ru']], $this->call(['k', null, ['num' => 5]]));
    }

    public function testPdoToolsOrder(): void
    {
        $this->assertSame(['текст', ['k', ['num' => 5], 'ru']], $this->call(['k', ['num' => 5]]));
        $this->assertSame(['текст', ['k', ['num' => 5], 'en']], $this->call(['k', ['num' => 5], 'en']));
        $this->assertSame(['текст', ['k', [], 'ru']], $this->call(['k', []]));
    }

    public function testMissingKeyIsEmpty(): void
    {
        $this->assertSame('', $this->call(['missing', ['num' => 5]])[0]);
    }
}
