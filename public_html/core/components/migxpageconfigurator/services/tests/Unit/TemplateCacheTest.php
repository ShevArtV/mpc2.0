<?php

namespace MpcTests\Unit;

use MpcTests\Stubs\ResolverModx;
use PHPUnit\Framework\TestCase;

/** Обновление убирает шаблоны, собранные pdoTools с модификаторами прежней версии. */
class TemplateCacheTest extends TestCase
{
    public function testCompiledTemplatesAreDropped(): void
    {
        $modx = new ResolverModx();
        $modx->options['core_path'] = MODX_CORE_PATH;
        $modx->options['pdotools_cache_path'] = '{core_path}cache/own/';
        $files = [];
        foreach (['cache/own', 'cache/pdotools', 'cache/default/pdotools'] as $dir) {
            @mkdir(MODX_CORE_PATH . $dir . '/file', 0755, true);
            $files[] = MODX_CORE_PATH . $dir . '/file/t.php';
        }
        $kept = MODX_CORE_PATH . 'cache/own/t.php';
        array_map('touch', array_merge($files, [$kept]));
        $resolver = dirname(__DIR__, 6) . '/_build/resolvers/Dopcache.php';
        try {
            $modx->resolve($resolver, 2);
            $this->assertCount(3, array_filter($files, 'is_file'), 'удаление пакета кэш не трогает');
            $modx->resolve($resolver, 1);
            $this->assertSame([], array_filter($files, 'is_file'));
            $this->assertFileExists($kept);
            $this->assertArrayHasKey('default', $modx->refreshed);
        } finally {
            array_map('unlink', array_filter(array_merge($files, [$kept]), 'is_file'));
            foreach (['own/file', 'own', 'pdotools/file', 'pdotools', 'default/pdotools/file', 'default/pdotools', 'default', ''] as $dir) {
                @rmdir(MODX_CORE_PATH . 'cache/' . $dir);
            }
        }
    }
}
