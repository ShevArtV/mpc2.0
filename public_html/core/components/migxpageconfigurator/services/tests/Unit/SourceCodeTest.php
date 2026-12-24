<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\Render;
use MpcServices\Mpc;
use PHPUnit\Framework\TestCase;

/** Ошибки, которые PHP показывает только во время выполнения. */
class SourceCodeTest extends TestCase
{
    /** @return string[] */
    private function files(): array
    {
        $src  = dirname((new \ReflectionClass(Mpc::class))->getFileName());
        $root = is_dir(dirname($src) . '/elements') ? dirname($src) : dirname($src, 2);
        $all  = [];
        foreach ([$src, $root . '/elements', $root . '/processors', $root . '/console'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (substr((string)$file, -4) === '.php') {
                    $all[] = (string)$file;
                }
            }
        }
        return $all;
    }

    /** `"«$name»"`: буквы не из ASCII — допустимая часть имени переменной, кавычка прилипает к нему. */
    public function testVariableNamesAreAscii(): void
    {
        foreach ($this->files() as $file) {
            foreach (token_get_all((string)file_get_contents($file)) as $token) {
                if (is_array($token) && $token[0] === T_VARIABLE) {
                    $this->assertDoesNotMatchRegularExpression('/[\x80-\xff]/', $token[1], $file . ':' . $token[2]);
                }
            }
        }
    }

    public function testElementsCallExistingRenderMethods(): void
    {
        $calls = 0;
        foreach ($this->files() as $file) {
            preg_match_all('/\$Mpc->render->(\w+)\(/i', (string)file_get_contents($file), $m);
            foreach ($m[1] as $method) {
                $calls++;
                $this->assertTrue(method_exists(Render::class, $method), basename($file) . ': Render::' . $method);
            }
        }
        $this->assertGreaterThan(0, $calls);
    }
}
