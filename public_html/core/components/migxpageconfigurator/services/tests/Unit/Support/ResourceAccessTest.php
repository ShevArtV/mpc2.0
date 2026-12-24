<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Support\ResourceAccess;
use MpcTests\Stubs\ModxStub;
use PHPUnit\Framework\TestCase;

/** Право на страницу проверяется в её контексте и в админке. */
class ResourceAccessTest extends TestCase
{
    /** @param array<string,string[]> $policies контекст => политики на ресурс */
    private function access(array $policies, array $docContexts, bool $sudo = false, bool $auth = true): ResourceAccess
    {
        $modx = new class extends ModxStub {
            public $user;
            public $context;
            public array $policies = [];
            public array $docContexts = [];

            public function getTableName($class) { return 'site_content'; }

            public function prepare($sql)
            {
                return new class {
                    private int $id = 0;
                    public function execute(array $p): bool { $this->id = (int)$p[0]; return true; }
                    public function fetchColumn() { return $this->id === 7 ? 'shop' : false; }
                };
            }

            public function getContext(string $key)
            {
                return new class($key) {
                    private string $key;
                    public function __construct(string $key) { $this->key = $key; }
                    public function get($name) { return $this->key; }
                };
            }

            public function hasPermission($name): bool
            {
                return in_array($this->context->get('key'), $this->docContexts, true);
            }

            public function getObject(string $class, $conditions = null): ?object
            {
                $allowed = $this->policies[$this->context->get('key')] ?? [];
                return new class($allowed) {
                    private array $allowed;
                    public function __construct(array $allowed) { $this->allowed = $allowed; }
                    public function checkPolicy($name): bool { return in_array($name, $this->allowed, true); }
                };
            }
        };
        $modx->context     = $modx->getContext('mgr');
        $modx->policies    = $policies;
        $modx->docContexts = $docContexts;
        $modx->user        = new class($sudo, $auth) {
            private bool $sudo;
            private bool $auth;
            public function __construct(bool $sudo, bool $auth) { $this->sudo = $sudo; $this->auth = $auth; }
            public function get($name) { return $name === 'sudo' ? $this->sudo : null; }
            public function isAuthenticated($context): bool { return $this->auth; }
        };
        return new ResourceAccess($modx);
    }

    public function testFullRights(): void
    {
        $a = $this->access(['mgr' => ['save', 'view'], 'shop' => ['save', 'view']], ['mgr', 'shop']);
        $this->assertTrue($a->canSave(7));
        $this->assertTrue($a->canRead(7));
    }

    public function testReadOnlyPageIsNotSaved(): void
    {
        $a = $this->access(['mgr' => ['view'], 'shop' => ['view']], ['mgr', 'shop']);
        $this->assertFalse($a->canSave(7));
        $this->assertTrue($a->canRead(7));
    }

    /** Право менеджера, как в ядре: группе в контексте страницы хватает политики на ресурс. */
    public function testDocumentPermissionIsCheckedInManager(): void
    {
        $policies = ['mgr' => ['save'], 'shop' => ['save']];
        $this->assertTrue($this->access($policies, ['mgr'])->canSave(7));
        $this->assertTrue($this->access($policies, ['mgr', 'shop'])->canSave(7));
        $this->assertFalse($this->access($policies, ['shop'])->canSave(7));
        $this->assertFalse($this->access($policies, [])->canSave(7));
    }

    public function testPolicyRequiredInBothContexts(): void
    {
        $this->assertFalse($this->access(['mgr' => ['save']], ['mgr', 'shop'])->canSave(7));
        $this->assertFalse($this->access(['shop' => ['save']], ['mgr', 'shop'])->canSave(7));
    }

    public function testSudoGuestAndMissingPage(): void
    {
        $this->assertTrue($this->access([], [], true)->canSave(7));
        $this->assertFalse($this->access([], [], true)->canSave(8));
        $this->assertFalse($this->access([], [], true, false)->canSave(7));
    }
}
