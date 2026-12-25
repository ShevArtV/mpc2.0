<?php

namespace MpcTests\Unit;

use MpcTests\Stubs\ResolverModx;
use PHPUnit\Framework\TestCase;

/** Обновление меняет код плагина и добавляет события, а приоритеты и выключенность сайта не трогает. */
class PluginResolverTest extends TestCase
{
    private const MPC    = ['migxpageconfigurator', 'MigxPageConfigurator', '9bindevents.php', 'OnMODXInit'];
    private const EDITOR = ['mpcvisualeditor', 'mpcVisualEditor', 'mpcvisualeditor/resolvers/5plugins.php', 'OnWebPagePrerender'];

    private ResolverModx $modx;
    private string $core;

    protected function setUp(): void
    {
        $this->modx = new ResolverModx();
        $this->core = sys_get_temp_dir() . '/mpc-resolver-' . getmypid() . '/';
        $this->modx->options['core_path'] = $this->core;
        foreach (['OnMODXInit', 'OnDocFormSave', 'OnWebPagePrerender'] as $event) {
            $this->modx->insert('modEvent', ['name' => $event]);
        }
        foreach ([self::MPC, self::EDITOR] as [$package]) {
            $dir = $this->core . "components/$package/elements/plugins/";
            mkdir($dir, 0777, true);
            file_put_contents($dir . "plugin.$package.php", "<?php\nnew();\n");
        }
    }

    protected function tearDown(): void
    {
        foreach (['migxpageconfigurator', 'mpcvisualeditor'] as $package) {
            $dir = $this->core . "components/$package/elements/plugins";
            array_map('unlink', glob($dir . '/*'));
            for (; strlen($dir) >= strlen($this->core) - 1; $dir = dirname($dir)) {
                @rmdir($dir);
            }
        }
    }

    public function packages(): array
    {
        return ['mpc' => [self::MPC], 'mpcVE' => [self::EDITOR]];
    }

    private function resolvePackage(array $package, int $action): void
    {
        $file = $package[2];
        $root = dirname(__DIR__, 6) . '/_build/';
        self::assertTrue($this->modx->resolve($root . (strpos($file, '/') ? $file : 'resolvers/' . $file), $action));
    }

    private function plugin(array $package, array $row = []): int
    {
        return $this->modx->insert('modPlugin', $row + ['name' => $package[1], 'disabled' => 1, 'static' => 0, 'plugincode' => 'old();']);
    }

    /** @dataProvider packages */
    public function testUpgradeKeepsSiteSettings(array $package): void
    {
        $id = $this->plugin($package);
        $this->modx->insert('modPluginEvent', ['pluginid' => $id, 'event' => $package[3], 'priority' => 7, 'propertyset' => 3]);
        $this->resolvePackage($package, 1);

        self::assertSame([[1, 'new();']], array_map(static function (array $row): array {
            return [(int)$row[0], $row[1]];
        }, $this->modx->rows('modPlugin', 'disabled, plugincode')));
        $events = $this->modx->rows('modPluginEvent', 'event, priority, propertyset');
        self::assertEquals([$package[3], 7, 3], $events[0]);
        self::assertStringNotContainsString('ERROR', implode('', $this->modx->log));

        $this->resolvePackage($package, 1);
        self::assertSame($events, $this->modx->rows('modPluginEvent', 'event, priority, propertyset'));
    }

    /** @dataProvider packages */
    public function testMissingEventIsAdded(array $package): void
    {
        $id = $this->plugin($package);
        $this->resolvePackage($package, 0);
        self::assertContains([$id, $package[3], 0, 0], array_map(static function (array $row): array {
            return [(int)$row[0], $row[1], (int)$row[2], (int)$row[3]];
        }, $this->modx->rows('modPluginEvent', 'pluginid, event, priority, propertyset')));
    }

    public function testUnknownEventIsNotBound(): void
    {
        $this->plugin(self::MPC);
        $this->resolvePackage(self::MPC, 1);
        self::assertSame([['OnDocFormSave'], ['OnMODXInit']], $this->modx->rows('modPluginEvent', 'event'));
    }

    /** @dataProvider packages */
    public function testStaticPluginKeepsItsFile(array $package): void
    {
        $this->plugin($package, ['static' => 1]);
        $this->resolvePackage($package, 1);
        self::assertSame([['old();']], $this->modx->rows('modPlugin', 'plugincode'));
    }

    /** @dataProvider packages */
    public function testMissingFileKeepsCodeAndIsReported(array $package): void
    {
        $this->plugin($package);
        unlink($this->core . "components/{$package[0]}/elements/plugins/plugin.{$package[0]}.php");
        $this->resolvePackage($package, 1);
        self::assertSame([['old();']], $this->modx->rows('modPlugin', 'plugincode'));
        self::assertStringContainsString('ERROR', implode('', $this->modx->log));
        self::assertNotSame([], $this->modx->rows('modPluginEvent', 'event'));
    }

    /** @dataProvider packages */
    public function testNoPluginIsNotAnError(array $package): void
    {
        $this->resolvePackage($package, 1);
        self::assertSame([], $this->modx->rows('modPluginEvent', 'event'));
        self::assertSame([], $this->modx->log);
    }

    public function testEditorUninstallRemovesOnlyItsPlugin(): void
    {
        $this->plugin(self::MPC);
        $this->plugin(self::EDITOR);
        $this->resolvePackage(self::EDITOR, 2);
        self::assertSame([['MigxPageConfigurator']], $this->modx->rows('modPlugin', 'name'));
    }

    public function testRequiredEventsMatchPackage(): void
    {
        $build = dirname(__DIR__, 6) . '/_build/';
        preg_match_all("/^            '(\w+)',$/m", (string)file_get_contents($build . 'resolvers/9bindevents.php'), $m);
        preg_match_all("/'((?:On|pdoTools)\w+)'/", (string)file_get_contents($build . 'elements/plugins.php'), $declared);
        self::assertEqualsCanonicalizing(array_unique($declared[1]), $m[1]);
    }
}
