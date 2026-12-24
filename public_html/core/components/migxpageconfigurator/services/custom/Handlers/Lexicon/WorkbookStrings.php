<?php

namespace MpcServices\Handlers\Lexicon;

use OpenSpout\Reader\Exception\SharedStringNotFoundException;
use OpenSpout\Reader\XLSX\Creator\HelperFactory;
use OpenSpout\Reader\XLSX\Creator\InternalEntityFactory;
use OpenSpout\Reader\XLSX\Creator\ManagerFactory;
use OpenSpout\Reader\XLSX\Manager\OptionsManager;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyFactory;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyInterface;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Общие строки книги в памяти. Библиотека сама выбирает хранение по числу строк,
 * которое книга о себе сообщает; здесь объём уже проверен {@see WorkbookGuard}.
 */
final class WorkbookStrings extends CachingStrategyFactory implements CachingStrategyInterface
{
    /** @var string[] */
    private array $strings = [];
    private WorkbookGuard $guard;

    public function __construct(WorkbookGuard $guard)
    {
        $this->guard = $guard;
    }

    /** Даты читаются текстом в том виде, в каком их показывает таблица. */
    public static function reader(WorkbookGuard $guard): Reader
    {
        $helpers  = new HelperFactory();
        $managers = new ManagerFactory($helpers, new self($guard));
        $entities = new InternalEntityFactory($managers, $helpers);

        $reader = new Reader(new OptionsManager(), $helpers->createGlobalFunctionsHelper(), $entities, $managers);
        $reader->setShouldFormatDates(true);

        return $reader;
    }

    public function createBestCachingStrategy($sharedStringsUniqueCount, $tempFolder, $helperFactory): CachingStrategyInterface
    {
        return new self($this->guard);
    }

    public function addStringForIndex($sharedString, $sharedStringIndex): void
    {
        $this->guard->checkTime();
        $this->strings[$sharedStringIndex] = $sharedString;
    }

    public function closeCache(): void
    {
    }

    public function getStringAtIndex($sharedStringIndex): string
    {
        if (!isset($this->strings[$sharedStringIndex])) {
            throw new SharedStringNotFoundException('Shared string not found for index: ' . $sharedStringIndex);
        }
        return $this->strings[$sharedStringIndex];
    }

    public function clearCache(): void
    {
        $this->strings = [];
    }
}
