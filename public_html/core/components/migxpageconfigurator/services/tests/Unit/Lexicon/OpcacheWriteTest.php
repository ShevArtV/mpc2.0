<?php

namespace MpcTests\Unit\Lexicon;

use PHPUnit\Framework\TestCase;

/**
 * Кэш словарей собирается простым include сразу после записи (так читает файл сам MODX): прежний байт-код
 * отдал бы старые значения, и они остались бы в кэше до ручного сброса.
 */
class OpcacheWriteTest extends TestCase
{
    /** @dataProvider writers */
    public function testIncludeAfterWriteSeesNewText(string $write, string $expected): void
    {
        $dir = sys_get_temp_dir() . '/mpc_opw_' . bin2hex(random_bytes(4));
        mkdir($dir . '/ru', 0777, true);
        $script = $dir . '/run.php';
        file_put_contents($script, '<?php require $argv[1]; $d = $argv[2]; $f = $d . "/ru/p.inc.php";'
            . ' $text = function ($v) { return "<?php\n\$_lang[\'k\'] = \'" . $v . "\';\n"; };'
            . ' file_put_contents($f, $text("old")); touch($f, time() - 60);'
            . ' $r = function () use ($f) { $_lang = []; include $f; return $_lang["k"]; };'
            . ' $r(); ' . $write . ' echo (function_exists("opcache_get_status") && opcache_get_status(false)) ? "on " : "off ", $r();');
        $run = static function (string $ext) use ($script, $dir): string {
            return trim((string)shell_exec(escapeshellarg(PHP_BINARY) . $ext
                . ' -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.revalidate_freq=60 ' . escapeshellarg($script) . ' '
                . escapeshellarg(dirname(__DIR__, 3) . '/vendor/autoload.php') . ' ' . escapeshellarg($dir) . ' 2>&1'));
        };
        $out = $run('');
        if (strpos($out, 'off ') !== false) {
            $out = $run(' -d zend_extension=opcache');
        }
        @system('rm -rf ' . escapeshellarg($dir));
        if (strpos($out, 'off ') !== false) {
            $this->markTestSkipped('opcache недоступен в CLI');
        }
        $this->assertSame('on ' . $expected, $out);
    }

    public static function writers(): array
    {
        return [
            'словарь' => ['(new MpcServices\Handlers\Lexicon\LexiconStore($d))->write("ru", "p", ["k" => "new"]);', 'new'],
            'файл целиком' => ['MpcServices\Handlers\Support\AtomicFile::write($f, $text("new"));', 'new'],
            'через ссылку' => ['symlink($f, $d . "/l.inc.php"); MpcServices\Handlers\Support\AtomicFile::write($d . "/l.inc.php", $text("new"));', 'new'],
        ];
    }
}
