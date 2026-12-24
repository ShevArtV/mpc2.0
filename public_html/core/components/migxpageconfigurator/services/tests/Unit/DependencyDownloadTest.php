<?php

namespace MpcTests\Unit;

use MpcTests\Stubs\ResolverModx;
use PHPUnit\Framework\TestCase;

/** Зависимость не скачалась: причина названа, следов не осталось, повтор возможен. */
class DependencyDownloadTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mpc_dep_' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir . 'packages', 0755, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_merge(glob($this->dir . '*.zip'), glob($this->dir . 'packages/*.zip')));
        rmdir($this->dir . 'packages');
        rmdir($this->dir);
    }

    private function modx(string $answer, ?string $installed = null, bool $installs = true): ResolverModx
    {
        $modx = new class extends ResolverModx {
            public string $answer = '';
            public ?string $installed = null;
            public bool $installs = true;
            public array $version = ['code_name' => 'Revolution', 'full_version' => '2.8.10-pl'];
            public array $packages = [];

            public function getVersionData(): void {}

            public function getObject(string $class, $criteria): ?\MpcTests\Stubs\ResolverRow
            {
                return $class === 'transport.modTransportProvider' ? $this->provider() : null;
            }

            private function provider(): \MpcTests\Stubs\ResolverRow
            {
                $row = new class ($this->db, 'x', ['service_url' => 'https://repo.test/'], []) extends \MpcTests\Stubs\ResolverRow {
                    public string $answer = '';
                    public function request(...$args): object
                    {
                        return (object)['response' => $this->answer];
                    }
                };
                $row->answer = $this->answer;
                return $row;
            }

            private function package(array $data): \MpcTests\Stubs\ResolverRow
            {
                $row = new class ($this->db, 'x', $data, []) extends \MpcTests\Stubs\ResolverRow {
                    public bool $installs = true;
                    public string $state = 'new';
                    public function compareVersion(string $version, string $direction): bool { return true; }
                    public function save(): bool { $this->state = 'saved'; return true; }
                    public function install(): bool { $this->state = $this->installs ? 'installed' : 'broken'; return $this->installs; }
                    public function remove(): bool { $this->state = 'removed'; return true; }
                };
                $row->installs = $this->installs;
                return $row;
            }

            public function getIterator(string $class, array $criteria = []): array
            {
                return $criteria['package_name'] === 'pThumb' ? [$this->package(['installed' => $this->installed])]
                    : [$this->package(['installed' => '2026-01-01'])];
            }

            public function newObject(string $class, array $row = []): \MpcTests\Stubs\ResolverRow
            {
                return $this->packages[] = $this->package($row);
            }
        };
        [$modx->answer, $modx->installed, $modx->installs] = [$answer, $installed, $installs];
        $modx->options['core_path'] = $this->dir;
        $transport = new \xPDOTransport();
        $modx->resolve(dirname(__DIR__, 6) . '/_build/resolvers/1setup.php', 0, [], $transport);
        return $modx;
    }

    private function answer(string $location): string
    {
        return "<packages><package><name>pThumb</name><signature>pthumb-2.3.3-pl</signature><location>$location</location></package></packages>";
    }

    private function archive(): string
    {
        $zip = new \ZipArchive();
        $zip->open($this->dir . 'ok.zip', \ZipArchive::CREATE);
        $zip->addFromString('manifest.php', '<?php');
        $zip->close();
        return $this->dir . 'ok.zip';
    }

    public function testReasonIsNamed(): void
    {
        foreach ([
            ''                                                 => 'не ответил',
            '<html><p>Ошибка</html>'                           => 'ответил не списком пакетов',
            '<error><message>нет доступа</message></error>'    => 'ответил отказом: нет доступа',
            '<packages></packages>'                            => 'в репозитории его нет',
            $this->answer($this->dir . 'нет.zip')              => 'архив не скачался',
        ] as $answer => $reason) {
            $log = implode("\n", $this->modx($answer)->log);
            $this->assertStringContainsString('ERROR Пакет <b>pThumb</b> не установлен: ', $log);
            $this->assertStringContainsString($reason, $log);
        }
    }

    public function testEmptyAndForeignFilesAreNotPackages(): void
    {
        foreach (['', '<html>404</html>', "PK\x03\x04обрывок"] as $body) {
            file_put_contents($this->dir . 'bad.zip', $body);
            $modx = $this->modx($this->answer($this->dir . 'bad.zip'));
            $this->assertSame([], $modx->packages);
            $this->assertSame([], glob($this->dir . 'packages/*'));
        }
    }

    public function testGoodArchiveIsInstalled(): void
    {
        $modx = $this->modx($this->answer($this->archive()));
        $this->assertSame('installed', $modx->packages[0]->state);
        $this->assertFileExists($this->dir . 'packages/pthumb-2.3.3-pl.transport.zip');
        $this->assertStringContainsString('<b>pThumb</b> was successfully installed', implode("\n", $modx->log));
        $row = $modx->packages[0];
        $this->assertSame(
            ['pthumb-2.3.3-pl', '2', '3', '3', 'pl', '0'],
            array_map([$row, 'get'], ['signature', 'version_major', 'version_minor', 'version_patch', 'release', 'release_index'])
        );
    }

    public function testFailedInstallLeavesNoRecord(): void
    {
        $modx = $this->modx($this->answer($this->archive()), null, false);
        $this->assertSame('removed', $modx->packages[0]->state);
        $this->assertSame([], glob($this->dir . 'packages/*'));
    }

    public function testInstalledPackageIsNotDownloadedAgain(): void
    {
        $modx = $this->modx($this->answer($this->archive()), '2026-01-01');
        $this->assertSame([], $modx->packages);
        $this->assertSame([], $modx->log);
    }
}
