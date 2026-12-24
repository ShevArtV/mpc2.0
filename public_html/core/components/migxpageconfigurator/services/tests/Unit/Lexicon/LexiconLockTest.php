<?php

namespace MpcTests\Unit\Lexicon;

use MpcServices\Handlers\Grabber\LexiconManager;
use MpcServices\Handlers\Lexicon\LexiconStore;
use MpcServices\Handlers\Lexicon\OrphanRegistry;
use MpcServices\Handlers\LexiconSync;
use MpcServices\Handlers\LexiconWriter;
use MpcServices\Handlers\PendingTranslations;
use MpcTests\Stubs\ModxStub;
use PHPUnit\Framework\TestCase;

/** Два процесса правят разные ключи одного словаря — сохраняются обе правки. */
class LexiconLockTest extends TestCase
{
    private const EDITS = 150;
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mpc_lock_' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir . 'lexicon/ru', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** Тело дочернего процесса. */
    public static function edit(string $mode, string $root, string $who): void
    {
        $base   = $root . 'lexicon/';
        $writer = new LexiconWriter(new ModxStub(), ['corePath' => $root, 'lexiconPath' => 'lexicon', 'culture' => 'ru']);
        $sync   = new LexiconSync($base, 'ru', ['ru', 'en']);
        for ($i = 0; $i < self::EDITS; $i++) {
            $key = $who . $i;
            if ($mode === 'orphan') {
                (new OrphanRegistry($base))->record('ru', 'page', [$key => '1']);
            } elseif ($mode === 'writer') {
                $writer->set('page', $key, '1');
            } elseif ($mode === 'sync') {
                $sync->syncKey('page', $key, '1', 'ru');
            } else {
                (new PendingTranslations($base))->remove('en', 'page', $key);
            }
        }
    }

    /** @dataProvider modes */
    public function testNoEditIsLost(string $mode, string $lang): void
    {
        $base = $this->dir . 'lexicon/';
        $all  = [];
        for ($i = 0; $i < self::EDITS; $i++) {
            array_push($all, 'a' . $i, 'b' . $i);
        }
        $pending = new PendingTranslations($base);
        if ($mode === 'pending') {
            $pending->save('en', 'page', array_merge($all, ['rest']));
        }
        $script = $this->dir . 'run.php';
        file_put_contents($script, '<?php require $argv[1]; require_once $argv[2]; \\' . self::class . '::edit($argv[3], $argv[4], $argv[5]);');
        $processes = [];
        foreach (['a', 'b'] as $who) {
            $command = array_map('escapeshellarg', [PHP_BINARY, $script, dirname(__DIR__, 2) . '/bootstrap.php', __FILE__, $mode, $this->dir, $who]);
            $processes[] = popen(implode(' ', $command) . ' 2>&1', 'r');
        }
        foreach ($processes as $process) {
            $this->assertSame('', stream_get_contents($process));
            pclose($process);
        }
        if ($mode === 'pending') {
            $this->assertSame(['rest'], $pending->load('en', 'page'));
            return;
        }
        $saved = array_keys($mode === 'orphan'
            ? (new OrphanRegistry($base))->load('ru', 'page')
            : (new LexiconStore($base))->read($lang, 'page'));
        $this->assertSame([], array_values(array_diff($all, $saved)));
        if ($mode === 'sync') {
            $this->assertSame([], array_values(array_diff($all, $pending->load('en', 'page'))));
        }
    }

    public static function modes(): array
    {
        return [['orphan', 'ru'], ['writer', 'ru'], ['sync', 'en'], ['pending', '']];
    }

    /** Нарезка читает словарь задолго до записи: правка соседа за это время остаётся. */
    public function testLongCutKeepsNeighbourEdits(): void
    {
        $ru   = $this->dir . 'lexicon/ru/';
        $put  = static function (array $entries) use ($ru): void {
            file_put_contents($ru . 'page.inc.php', '<?php $_lang = ' . var_export($entries, true) . ';');
        };
        $put(['mine' => '1', 'other' => '1', 'gone' => '1', 'dropped' => '1']);
        $manager = new LexiconManager(new ModxStub(), [
            'basePathToLexiconFile' => $ru, 'skipLexiconSync' => true, 'allowedTags' => [''], 'allowModxTags' => false,
        ]);
        $entries = $manager->getLexicons('page', $ru);
        $put(['mine' => '1', 'other' => '2', 'new' => '2', 'dropped' => '1']);
        $entries['mine'] = '3';
        unset($entries['dropped']);
        // Не встреченный нарезкой ключ остаётся — его удаляет отдельное действие.
        $expected = ['mine' => '3', 'other' => '2', 'new' => '2', 'dropped' => '1'];
        $manager->createLexicons(['page' => $entries]);
        $this->assertEquals($expected, (new LexiconStore($this->dir . 'lexicon/'))->read('ru', 'page'));

        // Следующая страница той же нарезки передаёт прежние значения.
        $manager->createLexicons(['page' => $entries]);
        $this->assertEquals($expected, (new LexiconStore($this->dir . 'lexicon/'))->read('ru', 'page'));
    }
}
