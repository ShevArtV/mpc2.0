<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\FenomDataGuard;
use PHPUnit\Framework\TestCase;

class FenomDataGuardTest extends TestCase
{
    private function output(string $value, string $template = '<h1>%s</h1>', string $allowed = ''): string
    {
        $data = (new FenomDataGuard($allowed))->protect(['title' => $value]);
        return FenomDataGuard::finalize(sprintf($template, $data['title']));
    }

    /** @dataProvider ordinaryValues */
    public function testOrdinaryValueIsNotChanged(string $value): void
    {
        $this->assertSame("<h1>$value</h1>", $this->output($value));
    }

    public function ordinaryValues(): array
    {
        return [
            ['Обычный текст'],
            ['Цена: 100 $ (со скидкой) — «кавычки»'],
            ['<p class="a" style="color: #fff">It\'s a | b => c</p>'],
            ['a { color: red }'],
            ["{'page_title' | lexicon}"],
            ['текст {\'page.title-1\'|lexicon} текст'],
            ['{"a":[1,2,{"b":"c d"}]}'],
            ['C:\\dir\\file'],
            ['[[*pagetitle]]'],
        ];
    }

    public function testMarkupInValueIsShownAsText(): void
    {
        $this->assertSame('<h1>&#123;$x}</h1>', $this->output('{$x}'));
        $this->assertSame('<h1>&#35;#$x}</h1>', $this->output('##$x}'));
    }

    public function testMarkupInJsonStringsIsShownAsText(): void
    {
        $this->assertStringNotContainsString('{$x}', $this->output('[{"a":"{$x}"}]'));
    }

    public function testValueCannotLeaveStringLiteralOfTag(): void
    {
        $out = $this->output("a' | upper ~ 'b", "{'mpcProbe' | snippet: ['t' => '%s']}");
        $this->assertStringStartsWith("&#123;'mpcProbe'", $out); // тег целиком выведен текстом
    }

    public function testScriptBlockHasNoEntities(): void
    {
        $out = $this->output('{$x}', '<script>var a = "%s";</script>');
        $this->assertSame('<script>var a = "{ $x}";</script>', $out);
    }

    public function testForeignMarksAreRemoved(): void
    {
        $this->assertSame('<h1>&#123;$x}</h1>', $this->output("\u{FDD4}{\$x}"));
    }

    public function testAllowedFieldKeepsMarkup(): void
    {
        $this->assertSame('<h1>{$x}</h1>', $this->output('{$x}', '<h1>%s</h1>', 'other, title'));
    }

    public function testNestedAndSkippedKeys(): void
    {
        $guard = new FenomDataGuard();
        $data  = $guard->protect(['sections' => ['{$a}'], 'list' => [['t' => '{$b}']]], ['sections']);
        $this->assertSame(['{$a}'], $data['sections']);
        $this->assertSame('&#123;$b}', FenomDataGuard::finalize($data['list'][0]['t']));
        $this->assertSame('&#123;$b}', $guard->neutralize(['x' => ['t' => '{$b}']])['x']['t']);
    }

    public function testMarkupOfTemplateIsNotTouched(): void
    {
        $html = "{\$title} {'k' | lexicon} {if \$a}x{/if} ##b}";
        $this->assertSame($html, FenomDataGuard::finalize($html));
    }

    public function testValueEncodedByTemplate(): void
    {
        $data = (new FenomDataGuard())->protect(['t' => '{$x}']);
        $json = FenomDataGuard::finalize(json_encode(['t' => $data['t']]));
        $this->assertSame(['t' => '{$x}'], json_decode($json, true));
        $this->assertSame('%7B%24x%7D', FenomDataGuard::finalize(urlencode($data['t'])));
    }
}
