<?php

namespace MpcTests\Unit;

use MpcTests\Stubs\ResolverModx;
use PHPUnit\Framework\TestCase;

/** Повторная установка и обновление возвращают класс страницам-типам, остальные страницы не трогают. */
class TypeClassRestoreTest extends TestCase
{
    private const DOCUMENT = 'modDocument';
    private const TYPE     = 'mpcType';

    private ResolverModx $modx;

    protected function setUp(): void
    {
        $this->modx = new ResolverModx();
        foreach ([self::DOCUMENT, self::DOCUMENT, 'msProduct'] as $class) {
            $this->modx->insert('modResource', ['class_key' => $class]);
        }
    }

    private function resolver(): string
    {
        return dirname(__DIR__, 6) . '/_build/resolvers/0schema.php';
    }

    private function classes(): array
    {
        return array_column($this->modx->rows('modResource', 'class_key'), 0);
    }

    public function testTypesGetClassBack(): void
    {
        foreach ([0, 1] as $action) {
            $this->setUp();
            $this->modx->db->exec('INSERT INTO mpctypedata (id) VALUES (2), (3)');
            $this->modx->resolve($this->resolver(), $action);
            $this->assertSame([self::DOCUMENT, self::TYPE, 'msProduct'], $this->classes(), 'действие ' . $action);
            $this->assertContains('[MPC] Страницам-типам возвращён класс: 1', $this->modx->log);
            $this->assertStringNotContainsString('ERROR', implode('', $this->modx->log));
        }
    }

    public function testNothingToRestoreIsNotReported(): void
    {
        $this->modx->resolve($this->resolver(), 1);
        $this->assertSame([self::DOCUMENT, self::DOCUMENT, 'msProduct'], $this->classes());
        $this->assertStringNotContainsString('возвращён', implode('', $this->modx->log));
    }

    public function testUninstallLeavesPagesAlone(): void
    {
        $this->modx->db->exec('INSERT INTO mpctypedata (id) VALUES (2)');
        $this->modx->resolve($this->resolver(), 2);
        $this->assertSame([self::DOCUMENT, self::DOCUMENT, 'msProduct'], $this->classes());
    }

    public function testFailedUpdateIsReported(): void
    {
        $this->modx->db->exec('INSERT INTO mpctypedata (id) VALUES (2)');
        $this->modx->db->exec("CREATE TRIGGER deny BEFORE UPDATE ON modresource BEGIN SELECT RAISE(ABORT, 'нет'); END");
        $this->modx->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
        $this->modx->resolve($this->resolver(), 1);
        $this->assertContains('ERROR [MPC] Не удалось вернуть класс страницам-типам', $this->modx->log);
    }
}
