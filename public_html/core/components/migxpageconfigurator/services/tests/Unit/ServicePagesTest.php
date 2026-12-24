<?php

namespace MpcTests\Unit;

use MpcTests\Stubs\ResolverModx;
use PHPUnit\Framework\TestCase;

/** Служебные страницы ищутся по ID из настроек, чужие страницы с тем же псевдонимом не меняются. */
class ServicePagesTest extends TestCase
{
    private const DOCUMENT   = 'modDocument';
    private const COLLECTION = 'mpcTypeCollection';

    private ResolverModx $modx;

    protected function setUp(): void
    {
        $this->modx = new ResolverModx();
        $this->modx->insert('modTemplate', ['templatename' => 'Пустой шаблон']);
        $this->modx->insert('modTemplateVar', ['name' => 'contacts']);
    }

    private function run_(int $action = 1, array $options = []): void
    {
        $resolvers = dirname(__DIR__, 6) . '/_build/resolvers/';
        $this->assertFileExists($resolvers . '1resources.php');
        $this->modx->resolve($resolvers . '1resources.php', $action, $options);
        $this->modx->resolve($resolvers . '4systemsettings.php', $action, $options);
    }

    private function page(string $class, string $alias, string $context = 'web', array $row = []): int
    {
        return $this->modx->insert('modResource', $row + ['class_key' => $class, 'alias' => $alias, 'context_key' => $context, 'parent' => 0, 'template' => 1]);
    }

    private function setting(string $key, $value = ''): void
    {
        $this->modx->insert('modSystemSetting', ['key' => $key, 'value' => $value]);
    }

    private function pages(): array
    {
        return array_map(static function (array $row): string {
            return implode(' ', $row);
        }, $this->modx->rows('modResource', 'id, class_key, alias, context_key'));
    }

    public function testCleanInstallCreatesBothPages(): void
    {
        $this->setting('mpc_static_block_page_id');
        $this->setting('mpc_contacts_page_id');
        $this->run_(0);
        $this->assertSame(['1 ' . self::COLLECTION . ' page-types web', '2 ' . self::DOCUMENT . ' contacts web'], $this->pages());
        $this->assertSame([['1'], ['2']], array_map(static function ($row) {
            return [(string)$row[0]];
        }, $this->modx->rows('modSystemSetting', 'value')));
        $this->assertStringContainsString('Создана страница «Типы страниц»', json_encode($this->modx->log, JSON_UNESCAPED_UNICODE));
        $this->run_(1);
        $this->assertCount(2, $this->pages(), 'повтор ничего не создаёт');
    }

    public function testEmptyTemplateIsSetOnlyWhenNoneIsChosen(): void
    {
        $this->modx->insert('modTemplate', ['templatename' => 'Свой']);
        foreach ([[0, 1], [2, 2]] as [$before, $after]) {
            $id = $this->page(self::COLLECTION, 'types-' . $before, 'web', ['template' => $before]);
            $this->modx->db->exec("DELETE FROM " . $this->modx->getTableName('modSystemSetting'));
            $this->setting('mpc_static_block_page_id', $id);
            $this->run_(1);
            $templates = array_column($this->modx->rows('modResource', 'id, template'), 1, 0);
            $this->assertEquals($after, $templates[$id]);
        }
    }

    public function testForeignPageInOtherContextIsNotTouched(): void
    {
        $this->page(self::DOCUMENT, 'page-types', 'shop');
        $this->page(self::DOCUMENT, 'contacts', 'shop');
        $this->run_(0);
        $this->assertSame([
            '1 ' . self::DOCUMENT . ' page-types shop',
            '2 ' . self::DOCUMENT . ' contacts shop',
            '3 ' . self::COLLECTION . ' page-types web',
            '4 ' . self::DOCUMENT . ' contacts web',
        ], $this->pages());
    }

    public function testForeignPageWithContentKeepsAlias(): void
    {
        $this->page(self::DOCUMENT, 'page-types', 'web', ['content' => '<p>Статья</p>']);
        $this->page(self::DOCUMENT, 'contacts');
        $this->run_(0);
        $this->assertSame([
            '1 ' . self::DOCUMENT . ' page-types web',
            '2 ' . self::DOCUMENT . ' contacts web',
            '3 ' . self::COLLECTION . ' mpc-page-types web',
        ], $this->pages());
    }

    public function testPageOfAnotherClassIsNotConverted(): void
    {
        $id = $this->page('msProduct', 'page-types');
        $this->page(self::DOCUMENT, 'contacts', 'web', ['parent' => $id]);
        $this->modx->db->exec('INSERT INTO mpctypedata (id) VALUES (2)');
        $this->run_(1);
        $this->assertSame([
            '1 msProduct page-types web',
            '2 ' . self::DOCUMENT . ' contacts web',
            '3 ' . self::COLLECTION . ' mpc-page-types web',
        ], $this->pages());
    }

    public function testFormerContainerGetsClassBack(): void
    {
        $id = $this->page(self::DOCUMENT, 'renamed-types', 'web', ['content' => 'x']);
        $this->page('msProduct', 'contacts', 'web', ['parent' => $id]);
        $this->modx->db->exec('INSERT INTO mpctypedata (id) VALUES (2)');
        $this->setting('mpc_static_block_page_id', $id);
        $this->run_(1);
        $this->assertSame(['1 ' . self::COLLECTION . ' renamed-types web', '2 msProduct contacts web'], $this->pages());
    }

    public function testRenamedContactsAreFoundById(): void
    {
        $this->page(self::COLLECTION, 'page-types');
        $this->setting('mpc_contacts_page_id', $this->page(self::DOCUMENT, 'kontakty'));
        $this->run_(1);
        $this->assertSame(['1 ' . self::COLLECTION . ' page-types web', '2 ' . self::DOCUMENT . ' kontakty web'], $this->pages());
    }

    public function testLostPageIdIsReplaced(): void
    {
        $this->page(self::COLLECTION, 'page-types');
        $this->page(self::DOCUMENT, 'contacts');
        $this->setting('mpc_static_block_page_id', 77);
        $this->setting('mpc_contacts_page_id', 78);
        $this->run_(1);
        $this->assertEquals([[1], [2]], $this->modx->rows('modSystemSetting', 'value'));
    }
}
