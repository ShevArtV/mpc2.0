<?php

namespace MpcTests\Unit;

use MpcServices\Cli\FenomCheck;
use MpcServices\Handlers\FenomFieldScan;
use MpcTests\Stubs\ResolverModx;
use PHPUnit\Framework\TestCase;

/** Журнал установки и `fenom check` называют одни и те же поля; ошибка чтения установку не прерывает. */
class FenomFieldsReportTest extends TestCase
{
    private \PDO $db;
    public string $allowed = '';

    protected function setUp(): void
    {
        $fields = (new \ReflectionClass(FenomFieldScan::class))->getConstant('RESOURCE_FIELDS');
        $this->db = new \PDO('sqlite::memory:');
        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
        $this->db->exec('CREATE TABLE x_site_tmplvars (id INTEGER, name, default_text)');
        $this->db->exec('CREATE TABLE x_site_tmplvar_contentvalues (tmplvarid, contentid, value)');
        $this->db->exec('CREATE TABLE x_site_content (id INTEGER, deleted, ' . implode(', ', $fields) . ')');
        $this->db->exec("INSERT INTO x_site_tmplvars VALUES (1, 'img', ''), (2, 'note', '{\$d}')");
        $this->db->exec('INSERT INTO x_site_content (id, deleted, introtext) VALUES (1, 0, \'{$i}\'), (2, 1, \'{$i}\'), (3, 0, \'Цена $5\')');
        $this->db->exec("INSERT INTO x_site_tmplvar_contentvalues VALUES (2, 1, 'текст'), (1, 2, '{\$deleted}')");
        for ($id = 11; $id <= 17; $id++) {
            $this->db->exec("INSERT INTO x_site_content (id, deleted) VALUES ($id, 0)");
            $this->db->exec("INSERT INTO x_site_tmplvar_contentvalues VALUES (1, $id, '{\$a}')");
        }
    }

    public function testScanReadsLiveValuesOnly(): void
    {
        $found = (new FenomFieldScan())->scan($this->modx());
        self::assertSame(['img' => 7, 'introtext' => 1, 'note' => 1], array_map(static function (array $row): int {
            return $row['count'];
        }, $found));
        self::assertSame(['ресурс 1'], $found['introtext']['where']);
        self::assertSame(['TV note (по умолчанию)'], $found['note']['where']);
    }

    public function testCommandNamesFieldsAndReadyValue(): void
    {
        $this->allowed = 'alt';
        $result = (new FenomCheck($this->modx()))->run();
        self::assertFalse($result['success']);
        self::assertSame('alt,img,introtext,note', $result['data']['suggested']);
        self::assertStringContainsString(
            'img — значений: 7 (ресурс 11, ресурс 12, ресурс 13, ресурс 14, ресурс 15 и ещё 2). Например: {$a}',
            $result['message']
        );
        self::assertStringContainsString('note — значений: 1 (TV note (по умолчанию)). Например', $result['message']);

        self::assertStringContainsString("mpc_fenom_allowed_fields = alt,img,introtext,note\nНастройку контекста", $result['message']);
        self::assertSame(['img', 'introtext', 'note'], array_keys($result['data']['fields']));

        $this->db->exec('DELETE FROM x_site_tmplvar_contentvalues WHERE contentid > 15');
        $result = (new FenomCheck($this->modx()))->run('');
        self::assertSame('img,introtext,note', $result['data']['suggested']);
        self::assertSame(implode("\n", [
            'Fenom в этих полях выводится текстом:',
            '  img — значений: 5 (ресурс 11, ресурс 12, ресурс 13, ресурс 14, ресурс 15). Например: {$a}',
            '  introtext — значений: 1 (ресурс 1). Например: {$i}',
            '  note — значений: 1 (TV note (по умолчанию)). Например: {$d}',
            'Если он должен исполняться и поля заполняют доверенные менеджеры, задайте mpc_fenom_allowed_fields = img,introtext,note',
            'Настройку контекста проверяйте отдельно: --ctx=<контекст>',
        ]), $result['message']);

        $result = (new FenomCheck($this->modx()))->run('img,introtext,note');
        self::assertTrue($result['success']);
        self::assertSame(['fields' => []], $result['data']);
    }

    public function testInstallLogNamesFieldsAndReadyValue(): void
    {
        $this->allowed = 'alt';
        self::assertSame([
            '[MPC] Fenom в поле «img» выводится текстом: значений 7, ресурс 11, ресурс 12, ресурс 13, ресурс 14, ресурс 15 и ещё 2',
            '[MPC] Fenom в поле «introtext» выводится текстом: значений 1, ресурс 1',
            '[MPC] Fenom в поле «note» выводится текстом: значений 1, TV note (по умолчанию)',
            '[MPC] Чтобы Fenom в этих полях исполнялся, задайте mpc_fenom_allowed_fields = alt,img,introtext,note'
            . ' (только поля, которые заполняют доверенные менеджеры). Примеры значений: console/mpc fenom check',
        ], $this->install(1));
    }

    public function testInstallLogIsSilentWhenNothingFound(): void
    {
        self::assertSame([], $this->install(2));
        $this->allowed = 'img,introtext,note';
        self::assertSame([], $this->install(0));
    }

    public function testReadErrorDoesNotBreakInstall(): void
    {
        $this->db->exec('DROP TABLE x_site_content');
        $log = $this->install(1);
        self::assertCount(1, $log);
        self::assertStringContainsString('Поля с Fenom не проверены: Не удалось прочитать поля сайта: HY000 1 no such table', $log[0]);
    }

    /** @return string[] журнал */
    private function install(int $action): array
    {
        $modx = new class($this->db) extends ResolverModx {
            private \PDO $site;
            public function __construct(\PDO $site)
            {
                parent::__construct();
                $this->site = $site;
            }
            public function query(string $sql)
            {
                return $this->site->query($sql);
            }
            public function errorInfo(): array
            {
                return $this->site->errorInfo();
            }
        };
        $modx->options = ['table_prefix' => 'x_', 'mpc_fenom_allowed_fields' => $this->allowed, 'core_path' => dirname(__DIR__, 5) . '/'];
        self::assertTrue($modx->resolve(dirname(__DIR__, 6) . '/_build/resolvers/Efenomfields.php', $action));
        return $modx->log;
    }

    private function modx(): \modX
    {
        $modx = $this->getMockBuilder(\modX::class)->disableOriginalConstructor()->addMethods(['query', 'errorInfo'])->onlyMethods(['getOption'])->getMock();
        $modx->method('query')->willReturnCallback(function (string $sql) {
            return $this->db->query($sql);
        });
        $modx->method('getOption')->willReturnCallback(function (string $key) {
            return ['table_prefix' => 'x_', 'mpc_fenom_allowed_fields' => $this->allowed][$key] ?? '';
        });
        return $modx;
    }
}
