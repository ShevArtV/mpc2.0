<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\FenomDataGuard;
use MpcServices\Handlers\FenomFormatter;
use PHPUnit\Framework\TestCase;

class FenomDataGuardTest extends TestCase
{
    private function fenomOutput(string $value, string $template = '<h1>%s</h1>', string $allowed = ''): string
    {
        $data = (new FenomDataGuard($allowed))->protect(['title' => $value]);
        return FenomDataGuard::finalize(sprintf($template, $data['title']));
    }

    /** @dataProvider ordinaryValues */
    public function testOrdinaryValueIsNotChanged(string $value): void
    {
        $this->assertSame("<h1>$value</h1>", $this->fenomOutput($value));
    }

    public static function ordinaryValues(): array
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
        $this->assertSame('<h1>&#123;$x}</h1>', $this->fenomOutput('{$x}'));
        $this->assertSame('<h1>&#35;#$x}</h1>', $this->fenomOutput('##$x}'));
    }

    public function testMarkupInJsonStringsIsShownAsText(): void
    {
        $this->assertStringNotContainsString('{$x}', $this->fenomOutput('[{"a":"{$x}"}]'));
    }

    public function testValueCannotLeaveStringLiteralOfTag(): void
    {
        $out = $this->fenomOutput("a' | upper ~ 'b", "{'mpcProbe' | snippet: ['t' => '%s']}");
        $this->assertStringStartsWith("&#123;'mpcProbe'", $out); // тег целиком выведен текстом
    }

    public function testScriptBlockHasNoEntities(): void
    {
        $out = $this->fenomOutput('{$x}', '<script>var a = "%s";</script>');
        $this->assertSame('<script>var a = "{ $x}";</script>', $out);
    }

    public function testForeignMarksAreRemoved(): void
    {
        $this->assertSame('<h1>&#123;$x}</h1>', $this->fenomOutput("\u{FDD4}{\$x}"));
    }

    public function testAllowedFieldKeepsMarkup(): void
    {
        $this->assertSame('<h1>{$x}</h1>', $this->fenomOutput('{$x}', '<h1>%s</h1>', 'other, title'));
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

    /** Рендер секции: значения → `##` в `{` → снятие меток, тем же порядком, что в Render. */
    private function render(string $template, array $values): string
    {
        $data = (new FenomDataGuard())->protect($values);
        $html = strtr($template, array_combine(
            array_map(static fn($k) => "<$k>", array_keys($data)),
            array_values($data)
        ));
        return FenomDataGuard::finalize(FenomFormatter::quoteSnippetParamValues(
            FenomFormatter::convertStaticHashToBrace($html)
        ));
    }

    /** @dataProvider joinedValues */
    public function testNeighbourValuesDoNotFormTag(string $template, array $values): void
    {
        $this->assertDoesNotMatchRegularExpression('/\{[^ \t\r\n}]|##/', $this->render($template, $values));
    }

    public static function joinedValues(): array
    {
        return [
            'два поля'             => ['<a><b>', ['a' => '{', 'b' => '$.x.y}']],
            'три поля'             => ['<a><b><c>', ['a' => '{', 'b' => '$', 'c' => 'x}']],
            'решётки двух полей'   => ['<a><b>', ['a' => '#', 'b' => '#$.x.y}']],
            'решётка шаблона до'   => ['#<a>', ['a' => '#$.x.y}']],
            'решётка шаблона после' => ['<a>#<b>', ['a' => 'x#', 'b' => '$.x.y}']],
            'три решётки'          => ['<a>', ['a' => '###$x}']],
            'в script'             => ['<script><a><b></script>', ['a' => '{', 'b' => '$.x.y}']],
            'вертикальный пробел'  => ['<a>', ['a' => "{\f\$x}"]],
        ];
    }

    public function testLoopItemsAndKeysDoNotFormTag(): void
    {
        $rows = (new FenomDataGuard())->protect(['l' => [['t' => '{'], ['t' => '$x}'], '{$k}' => 'v']])['l'];
        $html = FenomDataGuard::finalize($rows[0]['t'] . $rows[1]['t'] . array_keys($rows)[2]);
        $this->assertSame('&#123;$x}&#123;$k}', $html);
    }

    public function testPiecesDoNotFormTagAfterFinalize(): void
    {
        $edge = $this->render('<a>', ['a' => '#']);
        $this->assertStringNotContainsString('##', $edge . $this->render('<a>', ['a' => '#$x}']));
        $edge = $this->render('<a>', ['a' => 'x{']);
        $this->assertStringNotContainsString('{', $edge);
    }

    /** @dataProvider literalBreaks */
    public function testValueDoesNotChangeDeferredTag(string $template, array $values): void
    {
        $this->assertStringStartsWith('&#123;', $this->render($template, $values));
    }

    public static function literalBreaks(): array
    {
        $tag = "##'<a><b><c>' | lexicon}";
        return [
            'модификатор'         => [$tag, ['a' => "x' | upper ~ 'y", 'b' => '', 'c' => '']],
            'модификатор в трёх'  => [$tag, ['a' => "x'", 'b' => ' | upper ~ ', 'c' => "'y"]],
            'переменная'          => [$tag, ['a' => "x' ~ \$y ~ '", 'b' => '', 'c' => '']],
            'системная, с точкой' => [$tag, ['a' => "x' ~ \$ .y.z ~ '", 'b' => '', 'c' => '']],
            'вызов'               => [$tag, ['a' => "x' ~ f(1) ~ '", 'b' => '', 'c' => '']],
            'вызов на стыке'      => [$tag, ['a' => "x' ~ f", 'b' => "(1) ~ '", 'c' => '']],
            'параметр'            => ["##'s' | snippet:['t' => '<a>']}", ['a' => "x', 'u' => 'y"]],
            'параметр на стыке'   => ["##'s' | snippet:['t' => '<a><b>']}", ['a' => "x', 'u' =", 'b' => "> 'y"]],
            'косая и кавычка'     => [$tag, ['a' => 'x\\', 'b' => "' | upper ~ '", 'c' => '']],
        ];
    }

    public function testDeferredTagKeepsOrdinaryValue(): void
    {
        $value = 'Цена f(x) | y => $5 #1';
        $this->assertSame("{'$value' | lexicon}", $this->render("##'<a>' | lexicon}", ['a' => $value]));
        $this->assertSame('{"\\$x" | lexicon}', $this->render('##"<a>" | lexicon}', ['a' => '$x']));
        $this->assertSame('{"\\\\\\$x" | lexicon}', $this->render('##"<a>" | lexicon}', ['a' => '\\$x']));
        $this->assertSame("{'C:\\\\' | lexicon}", $this->render("##'<a>' | lexicon}", ['a' => 'C:\\']));
    }

    public function testCommentEndDoesNotReachTag(): void
    {
        $this->assertSame("{'a *&#47; b' | lexicon}", $this->render("##'<a>' | lexicon}", ['a' => 'a */ b']));
        $this->assertSame("{'*&#47; b' | lexicon}", $this->render("##'*<a>' | lexicon}", ['a' => '/ b']));
        $this->assertSame('a */ b', $this->render('<a>', ['a' => 'a */ b']));
        $ignored = "{ignore}{'Accept':'*/*'}{/ignore}";
        $this->assertSame($ignored, FenomDataGuard::finalize($ignored));
    }

    public function testQuoteInTemplateCommentDoesNotHideTag(): void
    {
        $html = $this->render("{* it's *}##<a>} it's", ['a' => "\$x"]);
        $this->assertSame("{* it's *}&#123;\$x} it's", $html);
    }

    /** @dataProvider modifiers */
    public function testModifiersOfTemplateSeeSourceText(string $value, callable $modifier): void
    {
        $data = (new FenomDataGuard())->protect(['v' => $value]);
        $got  = array_map([FenomDataGuard::class, 'finalize'], (array)$modifier($data['v']));
        $this->assertSame((array)$modifier($value), $got);
    }

    public static function modifiers(): array
    {
        $split   = static fn($by) => static fn($v) => explode($by, $v);
        $replace = static fn($a, $b) => static fn($v) => str_replace($a, $b, $v);
        return [
            'split |'      => ["it's a|b|c", $split('|')],
            'split ||'     => ["it's a||b", $split('||')],
            'split | проб' => ["it's a | b", $split(' | ')],
            'split $'      => ['"a"$b', $split('$')],
            'replace ('    => ["it's 5 cm (big)", $replace('(', '[')],
            'replace f('   => ["it's f(x)", $replace('f(', '[')],
            'replace $'    => ['"x" $ab', $replace('$ab', 'Z')],
            'replace =>'   => ["it's a => b", $replace(' => ', '-')],
            'replace #'    => ['#about', $replace('#', '')],
        ];
    }

    public function testCodeInValueIsNotDistorted(): void
    {
        $css = '<style>a{ color: #fff } b{}</style><script>f(){} $("x")|y;</script>';
        $this->assertSame($css, $this->render('<a>', ['a' => $css]));
        $this->assertSame('#fff', (new FenomDataGuard())->protect(['c' => '#fff'])['c']);
    }

    public function testEscapedCharactersOfJsonValue(): void
    {
        $data = (new FenomDataGuard())->protect(['j' => '["\\u007b$x}","\\u0023\\u0023$x}","C:\\\\"]'])['j'];
        $rows = array_map([FenomDataGuard::class, 'finalize'], json_decode($data, true));
        $this->assertSame(['&#123;$x}', '&#35;#$x}', 'C:\\'], $rows);
    }
}
