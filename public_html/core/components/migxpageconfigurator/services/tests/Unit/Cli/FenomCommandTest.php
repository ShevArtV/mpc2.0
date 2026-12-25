<?php

namespace MpcTests\Unit\Cli;

use MpcServices\Cli\Cli;
use PHPUnit\Framework\TestCase;

/** Команда `fenom`: проверка в указанном контексте со списком из ключа, иначе подсказка. */
class FenomCommandTest extends TestCase
{
    /** @var string[] */
    private array $contexts = [];

    /** @return array{int,string} код и вывод */
    private function call(string ...$args): array
    {
        $filter = new class extends \php_user_filter {
            public static string $text = '';
            public function filter($in, $out, &$consumed, bool $closing): int
            {
                while ($bucket = stream_bucket_make_writeable($in)) {
                    self::$text .= $bucket->data;
                    $consumed += $bucket->datalen;
                }
                return PSFS_FEED_ME;
            }
        };
        stream_filter_register('mpc.capture', get_class($filter));
        $filter::$text = '';
        $filters = [stream_filter_append(STDOUT, 'mpc.capture'), stream_filter_append(STDERR, 'mpc.capture')];
        try {
            return [(new Cli($this->modx()))->run(array_merge(['mpc'], $args)), $filter::$text];
        } finally {
            array_map('stream_filter_remove', $filters);
        }
    }

    private function modx(): \modX
    {
        $modx = $this->getMockBuilder(\modX::class)->disableOriginalConstructor()->addMethods(['query', 'switchContext'])->getMock();
        $modx->method('switchContext')->willReturnCallback(function (string $context): bool {
            $this->contexts[] = $context;
            return true;
        });
        $modx->method('query')->willReturnCallback(static function (string $sql) {
            $db = new \PDO('sqlite::memory:');
            return $db->query(strpos($sql, 'v.contentid') ? "SELECT 5 AS contentid, 'img' AS name, '{\$a}' AS value" : 'SELECT 1 WHERE 0');
        });
        return $modx;
    }

    public function testFoundFieldsGiveCodeOne(): void
    {
        [$code, $text] = $this->call('fenom', 'check', '--ctx=en');
        self::assertSame(1, $code);
        self::assertStringContainsString('img — значений: 1 (ресурс 5)', $text);
        self::assertSame(['en'], $this->contexts);
    }

    public function testAllowedListReplacesSetting(): void
    {
        self::assertSame(0, $this->call('fenom', 'check', '--allowed=img')[0]);
        self::assertSame(1, $this->call('fenom', 'check', '--allowed=alt')[0]);
        self::assertSame(['web', 'web'], $this->contexts);
    }

    public function testUnknownActionShowsHint(): void
    {
        [$code, $text] = $this->call('fenom', 'fix');
        self::assertSame(1, $code);
        self::assertStringContainsString('fenom check [--ctx=web]', $text);
        self::assertStringNotContainsString('img', $text);
        self::assertSame([], $this->contexts);
    }

    public function testHelpNamesCommand(): void
    {
        self::assertStringContainsString('  fenom check [--ctx=web] [--allowed=поле,поле]', $this->call('help')[1]);
    }
}
