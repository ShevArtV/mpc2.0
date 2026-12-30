<?php

namespace MpcTests\Unit\Support;

use MpcServices\Handlers\Support\WriteRefused;

/** База или словарь запись не приняли: отказ, прежние данные на месте, события нет. */
class ResourceWriteStorageTest extends ResourceWriteCase
{
    /** @return array<string,array{0:bool,1:string,2:int,3:bool}> */
    public function refusals(): array
    {
        $out = [];
        foreach ([true, false] as $lexicons) {
            foreach (['field', 'row'] as $call) {
                foreach (['своя' => 1, 'копия' => 1, 'правка копии' => 2] as $case => $nth) {
                    $out["$call, $case, словари " . (int)$lexicons] = [$case === 'своя', $call, $nth, $lexicons];
                }
            }
        }
        return $out;
    }

    /** @dataProvider refusals */
    public function testRejectedWriteLeavesNoTrace(bool $own, string $call, int $nth, bool $lexicons): void
    {
        $this->prepareSite($own, $lexicons);
        foreach ([false, 'обрезано'] as $answer) {
            $this->site->writes = 0;
            $this->site->database = static fn(int $id, string $json, int $n) => $n === $nth ? $answer : true;
            $this->assertRefused('storage', fn() => $this->send($call));
            $this->assertGreaterThanOrEqual($nth, $this->site->writes, 'до нужной записи не дошло');
            $this->assertSame([], $this->site->saved);
        }
        $this->site->database = null;
        $this->send($call);
        $this->assertCount(1, $this->site->saved);
    }

    public function testRestoredDictionaryDropsTheTopicCache(): void
    {
        $this->prepareSite(false, true);
        $this->site->database = static fn(int $id, string $json, int $n): bool => $n !== 2;
        $this->assertRefused('storage', fn() => $this->send('row'));
        $this->assertCount(2, $this->site->refreshed, 'сброс после копии и после возврата');
        $this->assertSame(['lexicon_topics' => []], $this->site->refreshed[1]);
        $this->assertFileDoesNotExist($this->core . 'lexicon/ru/50.inc.php');
        $this->assertFileDoesNotExist($this->core . 'lexicon/en/50.inc.php');
    }

    public function testFailedRestoreIsReported(): void
    {
        $this->prepareSite(false, true);
        $this->site->database = static fn(int $id, string $json, int $n): bool => $n < 2;
        $this->assertReason('not_restored', fn() => $this->send('row'));
        $this->assertSame([], $this->site->saved);
        $this->assertFileDoesNotExist($this->core . 'lexicon/ru/50.inc.php', 'словарь возвращается и тогда');
    }

    public function testUnreadableDatabaseIsNotSuccess(): void
    {
        $this->prepareSite(true, false);
        $this->site->readDown = true;
        $this->assertReason('storage', fn() => $this->send('field'));
        $this->assertSame([], $this->site->saved);
    }

    public function testClosedDictionaryAndNoKey(): void
    {
        $this->prepareSite(true, true);
        $this->closed(function (): void {
            $this->assertRefused('storage', fn() => $this->send('field'));
        });
        $this->assertSame([], $this->site->saved);
        $this->assertSame(0, $this->site->writes);
    }

    public function testClosedDictionaryAndOwnKey(): void
    {
        $this->prepareSite(true, true);
        $this->closed(function (): void {
            $this->assertRefused('failed', fn() => $this->field());
        });
        $this->assertSame([], $this->site->saved);
    }

    public function testDictionaryClosedAfterTheCopy(): void
    {
        $this->prepareSite(false, true);
        $this->closeAfterCopy(true);
        $this->assertRefused('storage', fn() => $this->send('field'));
        $this->assertSame([], $this->site->saved);
    }

    public function testClosedDictionaryForAKnownKeyDropsTheCopy(): void
    {
        $this->prepareSite(false, true);
        $this->closeAfterCopy(true);
        $this->assertReason('failed', fn() => $this->field());
        $this->assertGreaterThan(1, $this->site->writes, 'копия не убрана из базы');
        $this->assertFileDoesNotExist($this->core . 'lexicon/ru/50.inc.php');
        $this->assertFileDoesNotExist($this->core . 'lexicon/en/50.inc.php');
        $this->assertSame([], $this->site->saved);
    }

    public function testDictionaryLeftBehindIsReported(): void
    {
        $this->prepareSite(false, true);
        $this->closeAfterCopy(false);
        try {
            $this->assertReason('not_restored', fn() => $this->field());
        } finally {
            chmod($this->core . 'lexicon/ru', 0755);
        }
        $this->assertFileDoesNotExist($this->core . 'lexicon/en/50.inc.php', 'второй язык возвращается и тогда');
        $this->assertSame([], $this->site->saved);
    }

    /** @dataProvider waits */
    public function testQueueWait($setting, int $seconds): void
    {
        if ($setting !== null) {
            $this->site->config['mpc_write_lock_wait'] = $setting;
        }
        $this->field();
        $this->assertStringStartsWith("SELECT GET_LOCK(?, $seconds) mpcve_", $this->site->locks[0]);
    }

    public function waits(): array
    {
        return ['нет настройки' => [null, 10], '3' => ['3', 3], 'не ждать' => ['0', 0], 'минус' => ['-1', 10], 'пусто' => ['', 10], 'слово' => ['долго', 10]];
    }

    private function prepareSite(bool $own, bool $lexicons): void
    {
        $this->site->config['mpc_use_lexicons'] = $this->site->_systemConfig['mpc_use_lexicons'] = $lexicons;
        if ($own) {
            $this->site->page(50, 5, 7, [$this->section()]);
            $this->lexicon->write('ru', '50', ['info_title' => 'Свой']);
        }
    }

    private function send(string $call): array
    {
        return $call === 'field' ? $this->field(['fieldName' => 'subtitle', 'value' => 'Подпись']) : $this->row();
    }

    /** Копия сохранена, затем каталог закрыли: слово записать уже нельзя. $reopen — к возврату он снова открыт. */
    private function closeAfterCopy(bool $reopen): void
    {
        $this->site->database = function (int $id, string $json, int $n) use ($reopen): bool {
            chmod($this->core . 'lexicon/ru', $n === 1 || !$reopen ? 0555 : 0755);
            return true;
        };
    }

    private function closed(callable $check): void
    {
        chmod($this->core . 'lexicon/ru', 0555);
        try {
            $check();
        } finally {
            chmod($this->core . 'lexicon/ru', 0755);
        }
    }

    private function assertReason(string $reason, callable $call): void
    {
        try {
            $call();
        } catch (WriteRefused $e) {
            $this->assertSame('mpc_write_err_' . $reason, $e->getMessage());
            return;
        }
        $this->fail('запись прошла, ожидался отказ ' . $reason);
    }
}
