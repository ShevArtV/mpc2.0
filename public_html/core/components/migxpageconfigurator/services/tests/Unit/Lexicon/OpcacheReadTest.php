<?php

namespace MpcTests\Unit\Lexicon;

use PHPUnit\Framework\TestCase;

/** Соседняя правка словаря видна сразу и при включённом opcache. */
class OpcacheReadTest extends TestCase
{
    public function testFreshReadUnderOpcache(): void
    {
        $dir = sys_get_temp_dir() . '/mpc_opc_' . getmypid();
        @mkdir($dir . '/ru', 0777, true);
        $script = $dir . '/run.php';
        file_put_contents($script, '<?php require $argv[1]; $f = $argv[2] . "/ru/p.inc.php";'
            . ' $w = function ($k) use ($f) { file_put_contents($f, "<?php\n\$_lang[\'" . $k . "\'] = \'1\';\n"); touch($f, time() - 60); };'
            . ' $w("a"); $s = new MpcServices\Handlers\Lexicon\LexiconStore($argv[2]); $s->read("ru", "p"); $w("b");'
            . ' echo (function_exists("opcache_get_status") && opcache_get_status(false)) ? "on " : "off ", implode(",", array_keys($s->read("ru", "p")));');
        $run = static function (string $ext) use ($script, $dir): string {
            return trim((string)shell_exec(escapeshellarg(PHP_BINARY) . $ext . ' -d opcache.enable=1 -d opcache.enable_cli=1 '
                . escapeshellarg($script) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/vendor/autoload.php') . ' '
                . escapeshellarg($dir) . ' 2>/dev/null'));
        };
        $out = $run('');
        if (strpos($out, 'on ') === false) {
            $out = $run(' -d zend_extension=opcache');
        }
        @system('rm -rf ' . escapeshellarg($dir));
        if (strpos($out, 'on ') === false) {
            $this->markTestSkipped('opcache недоступен в CLI');
        }
        $this->assertStringEndsWith('on b', $out);
    }
}
