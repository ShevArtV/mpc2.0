<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Support\PageKeys;
use PHPUnit\Framework\TestCase;

class PageKeysTest extends TestCase
{
    public function testTakenKeyIsBusy(): void
    {
        $keys = new PageKeys([]);
        $this->assertSame('k', $keys->take('k', null));
        $this->assertSame('k_1', $keys->take('k', null));
        $this->assertSame('k_1_1', $keys->take('k', null));
    }

    public function testOwnKeyIsFreeOnlyWhileNobodyElseHoldsIt(): void
    {
        $this->assertSame('k', (new PageKeys(['k']))->take('k', 'k'));
        $this->assertSame('k_1', (new PageKeys(['k', 'k']))->take('k', 'k'));
    }

    public function testEmptyFieldsHoldNoKey(): void
    {
        $this->assertFalse(PageKeys::shared(['a' => '', 'b' => ''], ''));
        $this->assertFalse(PageKeys::shared(['a' => 'k'], 'k'));
        $this->assertTrue(PageKeys::shared(['a' => 'k', 'rows' => '[{"b":"k"}]'], 'k'));
    }
}
