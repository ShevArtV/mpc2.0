<?php

namespace MpcTests\Unit;

use MpcServices\Handlers\Grabber;
use MpcServices\Mpc;
use PHPUnit\Framework\TestCase;

/** Словари страницы: при выключенных лексиконах имён страниц-источников нет, и это не ошибка. */
class LexiconFilenamesTest extends TestCase
{
    /** @return string[] */
    private function names(array $properties): array
    {
        $grabber = $this->createStub(Grabber::class);
        $grabber->properties = $properties;
        $grabber->method('getResourceIdentifierById')->willReturn('own-page');
        $class = new \ReflectionClass(Mpc::class);
        $mpc   = $class->newInstanceWithoutConstructor();
        foreach (['grabber' => $grabber, 'parentResourceIdCache' => [3 => 0]] as $name => $value) {
            $property = $class->getProperty($name);
            $property->setAccessible(true);
            $property->setValue($mpc, $value);
        }
        $method = $class->getMethod('getLexiconFilenames');
        $method->setAccessible(true);
        set_error_handler(static function ($code, $message) {
            throw new \ErrorException($message);
        });
        try {
            return $method->invoke($mpc, 16, 3);
        } finally {
            restore_error_handler();
        }
    }

    public function testLexiconsTurnedOff(): void
    {
        $this->assertSame(['own-page'], $this->names([]));
    }

    public function testLexiconsTurnedOn(): void
    {
        $this->assertSame(['static', 'contacts', 'own-page'], $this->names([
            'staticBlocksPageLexiconFilename' => 'static',
            'contactsPageLexiconFilename'     => 'contacts',
        ]));
    }
}
