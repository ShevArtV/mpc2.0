<?php

namespace MpcTests\Unit;

use PHPUnit\Framework\TestCase;

/** Повторная установка возвращает класс страницам-типам и контейнеру, остальные страницы не трогает. */
class TypeClassRestoreTest extends TestCase
{
    public function testTypesGetClassBack(): void
    {
        if (!class_exists('xPDOTransport')) {
            eval('class xPDOTransport { const PACKAGE_ACTION = "a"; const ACTION_INSTALL = 0; const ACTION_UPGRADE = 1; const ACTION_UNINSTALL = 2; }');
        }
        $db = new \PDO('sqlite::memory:');
        $db->exec('CREATE TABLE content (id INTEGER, class_key TEXT, alias TEXT); CREATE TABLE types (id INTEGER)');
        $insert = $db->prepare('INSERT INTO content VALUES (?, ?, ?)');
        foreach ([1 => 'modDocument', 2 => 'modDocument', 3 => 'msProduct', 4 => 'modDocument'] as $id => $class) {
            $insert->execute([$id, $class, $id === 4 ? 'page-types' : 'page-' . $id]);
        }
        $db->exec('INSERT INTO types VALUES (2), (3)');

        $modx = new class ($db) {
            private $db;
            public function __construct($db) { $this->db = $db; }
            public function addPackage(...$args) { return true; }
            public function getManager() { return $this; }
            public function createObjectContainer($class) { return true; }
            public function log(...$args) {}
            public function getTableName($class) { return $class === 'modResource' ? 'content' : 'types'; }
            public function prepare($sql) { return $this->db->prepare($sql); }
        };
        $transport = (object)['xpdo' => $modx];
        $options   = [\xPDOTransport::PACKAGE_ACTION => \xPDOTransport::ACTION_INSTALL];
        include dirname(__DIR__, 2 + 4) . '/_build/resolvers/0schema.php';

        $this->assertSame(
            [1 => 'modDocument', 2 => 'mpcType', 3 => 'msProduct', 4 => 'mpcTypeCollection'],
            $db->query('SELECT id, class_key FROM content ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR)
        );
    }
}
