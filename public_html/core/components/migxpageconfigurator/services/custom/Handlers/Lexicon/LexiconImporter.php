<?php

namespace MpcServices\Handlers\Lexicon;

/**
 * Сверка книги со словарями и запись её целиком.
 *
 * Операция плана занимает в несколько раз больше памяти, чем сама ячейка,
 * поэтому здесь операции не копятся: каждая сразу превращается в новое
 * содержимое файла или в строку конфликта. Запись начинается, когда посчитаны
 * все файлы.
 */
final class LexiconImporter
{
    private LexiconStore $store;
    private SnapshotStore $snapshots;

    public function __construct(LexiconStore $store, SnapshotStore $snapshots)
    {
        $this->store     = $store;
        $this->snapshots = $snapshots;
    }

    /**
     * Решения по ячейкам одного файла.
     *
     * @param array $base    значения на момент выгрузки: key => value
     * @param array $current значения сейчас: key => value
     * @param array $desired ячейки книги: key => value
     */
    public static function ops(string $lang, string $rid, array $base, array $current, array $desired): \Generator
    {
        $count = 0;
        foreach ($desired as $key => $value) {
            if ($count++ % 256 === 0) {
                WorkbookLimits::checkRoom();
            }
            yield LexiconMerge::planEntry(
                $lang,
                $rid,
                (string)$key,
                isset($base[$key]) ? (string)$base[$key] : null,
                isset($current[$key]) ? (string)$current[$key] : null,
                (string)$value
            );
        }
    }

    /**
     * Применить решение менеджера по конфликту. Решение приходит либо строкой,
     * либо парой с тем серверным значением, которое менеджеру ПОКАЗАЛИ. Второе
     * точнее: между показом конфликта и нажатием кнопки файл могли переписать,
     * и тогда решение принято по устаревшим данным.
     *
     * @param array   $resolutions адрес записи => 'mine'|'server' или ['decision'=>…, 'seen'=>…]
     * @param ?string $fresh       значение в файле сейчас
     */
    public static function decide(array $op, array $resolutions, ?string $fresh): array
    {
        $raw      = $resolutions[LexiconBatchService::address($op)] ?? '';
        $decision = is_array($raw) ? (string)($raw['decision'] ?? '') : (string)$raw;
        if ($decision === '') {
            return $op; // не решено — так и остаётся конфликтом
        }
        $op['seenCurrent'] = is_array($raw) && array_key_exists('seen', $raw)
            ? ($raw['seen'] === null ? null : (string)$raw['seen'])
            : $op['current'];
        return LexiconMerge::resolve($op, $decision, $fresh);
    }

    /**
     * @param SnapshotFile $base    снимок выгрузки
     * @param array $desired     lang => rid => key => value из книги; освобождается по ходу
     * @param array $resolutions решения по конфликтам
     * @return array{applied:int,cleared:int,summary:array,conflicts:array,failed:array,backup:string,written:array}
     *         written: lang => rid => ключи, получившие значение
     */
    public function run(SnapshotFile $base, array &$desired, array $resolutions): array
    {
        return $this->store->withLock(function (LexiconStore $store) use ($base, &$desired, $resolutions): array {
            $summary = LexiconMerge::summary([]);
            $planned = $written = $conflicts = [];
            $backup  = '';
            foreach (array_keys($desired) as $lang) {
                foreach (array_keys($desired[$lang]) as $rid) {
                    WorkbookLimits::checkInclude($store->path((string)$lang, (string)$rid));
                    $kv = $old = $store->read((string)$lang, (string)$rid);
                    $changed = false;
                    foreach (self::ops((string)$lang, (string)$rid, $base->part((string)$lang, (string)$rid), $old, $desired[$lang][$rid]) as $op) {
                        if ($op['action'] === LexiconMerge::CONFLICT) {
                            $op = self::decide($op, $resolutions, $op['current']);
                        }
                        $summary[$op['action']]++;
                        $summary['total']++;
                        if ($op['action'] === LexiconMerge::CONFLICT) {
                            $conflicts[] = $op;
                        } elseif ($op['action'] === LexiconMerge::CLEAR) {
                            unset($kv[$op['key']]);
                            $changed = true;
                        } elseif ($op['action'] === LexiconMerge::WRITE) {
                            $kv[$op['key']] = $store->sanitize((string)$op['desired']);
                            $written[$lang][$rid][] = $op['key'];
                            $changed = true;
                        }
                    }
                    unset($desired[$lang][$rid]);
                    if ($changed) {
                        $backup = $backup ?: $this->snapshots->backupDir('import');
                        $this->snapshots->backupFile($backup, (string)$lang, (string)$rid, $old);
                        $planned[$lang][$rid] = $kv;
                    }
                }
            }

            $done = $store->commit($planned, fn(string $lang, string $rid): array => $this->snapshots->backupOf($backup, $lang, $rid));
            $ok   = $done['failed'] === [];
            return [
                'applied'   => $ok ? $summary[LexiconMerge::WRITE] : 0,
                'cleared'   => $ok ? $summary[LexiconMerge::CLEAR] : 0,
                'summary'   => $summary,
                'conflicts' => $conflicts,
                'failed'    => $done['failed'],
                'backup'    => $backup,
                'written'   => $ok ? $written : [],
            ];
        });
    }
}
