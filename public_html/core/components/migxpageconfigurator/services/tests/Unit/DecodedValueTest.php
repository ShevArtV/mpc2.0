<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\FenomDataGuard;
use MpcServices\Plugins\pdoToolsOnFenomInit;
use PHPUnit\Framework\TestCase;

/** Значение, раскодированное шаблоном, защищено так же, как исходное; обычный текст не меняется. */
class DecodedValueTest extends TestCase
{
    private function fenom(): object
    {
        if (!class_exists('Fenom')) {
            eval('class Fenom { public $list = []; function getModifier($n) { return $this->list[$n] ?? null; } function addModifier($n, $f) { $this->list[$n] = $f; } }');
        }
        $fenom = (new \ReflectionClass('Fenom'))->newInstanceWithoutConstructor();
        $fenom->addModifier('urldecode', 'urldecode');
        $fenom->addModifier('base64_decode', 'base64_decode');
        $class  = new \ReflectionClass(pdoToolsOnFenomInit::class);
        $plugin = $class->newInstanceWithoutConstructor();
        $fenom->addModifier('json_decode', static function ($value) {
            return json_decode($value, true);
        });
        $props = $class->getProperty('scriptProperties');
        $props->setAccessible(true);
        $props->setValue($plugin, ['fenom' => $fenom]);
        $plugin->run();
        return $fenom;
    }

    public function testDecodedMarkupBecomesText(): void
    {
        $fenom = $this->fenom();
        foreach (['urldecode' => urlencode('{$a}'), 'base64_decode' => base64_encode('{$a}')] as $name => $value) {
            $html = FenomDataGuard::firstPass(static function () use ($fenom, $name, $value) {
                return '<p>' . ($fenom->getModifier($name))($value) . '</p>';
            });
            $this->assertSame('<p>&#123;$a}</p>', FenomDataGuard::finalize($html), $name);
        }
    }

    public function testOrdinaryTextIsDecodedAsBefore(): void
    {
        $decode = $this->fenom()->getModifier('urldecode');
        $value  = 'Цена 100 % & { скидка }';
        $this->assertSame($value, FenomDataGuard::finalize(FenomDataGuard::firstPass(static function () use ($decode, $value) {
            return $decode(urlencode($value));
        })));
        $this->assertSame('{$a}', $decode(urlencode('{$a}')), 'вне сборки страницы модификатор работает как в pdoTools');
    }

    public function testDecodedListsAndNumbers(): void
    {
        $decode = $this->fenom()->getModifier('json_decode');
        $html = FenomDataGuard::firstPass(static function () use ($decode) {
            return $decode('["{$a}"]')[0];
        });
        $this->assertSame('&#123;$a}', FenomDataGuard::finalize($html));
        $this->assertSame(5, FenomDataGuard::firstPass(static function () use ($decode) {
            return $decode('5');
        }));
    }

    public function testProtectedValueKeepsItsTextAfterDecoding(): void
    {
        $decode = $this->fenom()->getModifier('json_decode');
        foreach (['{$a}', '{x} (a) => b | c', 'a {5} #1', '#1 {'] as $text) {
            $json = (new FenomDataGuard())->protect(['f' => json_encode(['t' => $text, '{k' => [$text]])])['f'];
            $data = FenomDataGuard::firstPass(static function () use ($decode, $json) {
                return $decode($json);
            });
            foreach ([$data['t'], end($data)[0]] as $value) {
                $html = FenomDataGuard::finalize('<p>' . $value . '</p>');
                $this->assertDoesNotMatchRegularExpression('/\{\S/', $html, 'скобка перед непробелом — тег Fenom');
                $this->assertSame('<p>' . $text . '</p>', html_entity_decode($html), 'посетитель видит исходный текст');
            }
            $this->assertSame('<p>&#123;k</p>', FenomDataGuard::finalize('<p>' . array_keys($data)[1] . '</p>'));
        }
    }

    public function testForbiddenModifierStaysForbidden(): void
    {
        $this->assertNull($this->fenom()->getModifier('rawurldecode'));
    }
}
