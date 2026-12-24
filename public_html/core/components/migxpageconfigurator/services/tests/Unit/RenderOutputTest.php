<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\FenomDataGuard;
use MpcServices\Handlers\Render;
use MpcTests\Stubs\ModxStub;
use PHPUnit\Framework\TestCase;

/** Сборка страницы: секции и обёртка получают защищённые значения, файл страницы записывается или сбой виден. */
class RenderOutputTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mpc_render_' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir);
    }

    private function render(string $wrapper = ''): Render
    {
        $class  = new \ReflectionClass(Render::class);
        $render = $class->newInstanceWithoutConstructor();
        $set    = static function (string $name, $value) use ($class, $render): void {
            $property = $class->getProperty($name);
            $property->setAccessible(true);
            $property->setValue($render, $value);
        };
        $set('modx', new ModxStub());
        $set('fenomGuard', new FenomDataGuard(''));
        $set('wrapperTpl', $wrapper);
        $set('contacts', []);
        $set('properties', [
            'pdotoolsElementsPath' => $this->dir, 'pathToDist' => 'parsed/', 'pathToSections' => 'sections/', 'extension' => '.tpl',
            'baseSectionName' => 'mpc_base', 'staticBlocksPageId' => 1, 'contactsPageId' => 1, 'excludeFields' => [],
        ]);
        $set('pdo', new class {
            public function parseChunk(string $tpl, array $data): string
            {
                return $tpl === 'пусто' ? '' : '<p>' . ($data['title'] ?? '') . '</p>' . implode('', $data['sections'] ?? []);
            }
        });
        $set('response', new class extends \MpcServices\Helpers\Response {
            public array $errors = [];
            public function __construct() {}
            public function error(?string $method = '', ?string $msg = '', ?array $data = []): array
            {
                return $this->errors[] = [$msg];
            }
        });
        return $render;
    }

    private function call(Render $render, string $method, ...$args)
    {
        $method = new \ReflectionMethod(Render::class, $method);
        $method->setAccessible(true);
        return $method->invoke($render, ...$args);
    }

    public function testSectionsAreRenderedWithProtectedValues(): void
    {
        $sections = [
            ['MIGX_formname' => 'mpc_base', 'is_static' => 0, 'title' => 'база'],
            ['MIGX_formname' => 'text', 'is_static' => 0, 'title' => '{$x} один'],
            ['MIGX_formname' => 'text', 'is_static' => 0, 'title' => 'два'],
        ];
        $html = $this->call($this->render(), 'renderSections', $sections, ['id' => 5], [], []);
        $this->assertCount(2, $html);
        $this->assertStringContainsString('один', $html[0]);
        $this->assertStringNotContainsString('{$x}', $html[0]);
        $this->assertSame('<p>два</p>', $html[1]);
    }

    public function testWrapperKeepsSectionsMarkup(): void
    {
        $data = ['id' => 5, 'title' => '{$x}', 'sections' => ['<b>{$own}</b>']];
        $this->assertTrue($this->call($this->render('обёртка'), 'putToFile', $data));
        $html = file_get_contents($this->dir . 'parsed/5.tpl');
        $this->assertStringContainsString('<b>{$own}</b>', $html);
        $this->assertStringNotContainsString('{$x}', $html);
    }

    public function testFailureIsReported(): void
    {
        $empty = $this->render('пусто');
        $this->assertFalse($this->call($empty, 'putToFile', ['id' => 5, 'sections' => []]));
        $this->assertFileDoesNotExist($this->dir . 'parsed/5.tpl');
        mkdir($this->dir . 'parsed/6.tpl');
        $this->assertFalse($this->call($this->render('обёртка'), 'putToFile', ['id' => 6, 'sections' => []]));
        $this->assertCount(1, glob($this->dir . 'parsed/*'));
    }
}
