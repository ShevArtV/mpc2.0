<?php

namespace MpcServices\Handlers\Lexicon;

/**
 * Единственная точка чтения и записи файлов лексикона для всех писателей:
 * импорт XLSX, правка ключа в CMP, визуальный редактор, релизный CLI.
 *
 * Зачем один класс вместо трёх копий read-modify-write: между «посчитали план»
 * и «записали» в файл мог написать кто-то другой. Здесь весь цикл — чтение,
 * повторная сверка ожидаемого значения и запись — идёт под ОДНОЙ файловой
 * блокировкой (`<base>/.mpc-lexicon.lock`), а сама запись атомарна
 * (temp + rename), поэтому читатель никогда не видит полуфайл.
 *
 * Сверка expected обязательна: операция с несовпавшим `current` не пишется, а
 * возвращается со статусом `stale`. Тихой перезаписи чужой правки быть не может
 * ни при каком стечении обстоятельств.
 *
 * PURE file-IO, без modX.
 */
class LexiconStore
{
    /** Имя lock-файла. Точка-префикс прячет его от сканов `*.inc.php`. */
    private const LOCK_FILE = '.mpc-lexicon.lock';

    /** Файлы лексикона, которые не принадлежат ресурсам и не трогаются. */
    private const SYSTEM_RIDS = ['default', 'properties', 'setting'];

    private string $basePath;
    /** @var callable|null fn(string $value): string */
    private $sanitizer;
    /** @var resource|null */
    private $lockHandle = null;
    private int $lockDepth = 0;

    public function __construct(string $lexiconBasePath, ?callable $sanitizer = null)
    {
        $this->basePath = rtrim($lexiconBasePath, '/') . '/';
        $this->sanitizer = $sanitizer;
    }

    /** Путь к файлу лексикона. Компоненты пути чистятся от traversal. */
    public function path(string $lang, string $rid): string
    {
        return $this->basePath . \MpcServices\Handlers\Support\PathName::base($lang) . '/' . \MpcServices\Handlers\Support\PathName::base($rid) . '.inc.php';
    }

    /**
     * Чтение перед записью обязано видеть файл с диска: opcache сверяет дату
     * файла не чаще opcache.revalidate_freq и до этого отдаёт прежнюю версию —
     * соседняя правка была бы затёрта. После записи — то же: иначе кэш
     * словарей соберётся из прежней версии и останется таким до сброса.
     */
    public static function forgetCompiled(string $path): void
    {
        clearstatcache(true, $path);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    /** Содержимое файла: key => value. Нет файла — пустой массив. */
    public function read(string $lang, string $rid): array
    {
        $p = $this->path($lang, $rid);
        if (!is_file($p)) {
            return [];
        }
        $_lang = [];
        self::forgetCompiled($p);
        include $p;
        return is_array($_lang) ? $_lang : [];
    }

    /**
     * Значения по нескольким языкам и файлам разом: lang => rid => key => value.
     * Используется для сборки снимка при экспорте и `current` при импорте.
     */
    public function readMany(array $langs, array $rids): array
    {
        $out = [];
        foreach ($langs as $lang) {
            foreach ($rids as $rid) {
                $out[(string)$lang][(string)$rid] = $this->read((string)$lang, (string)$rid);
            }
        }
        return $out;
    }

    /** Существующие файлы лексикона языка (rid без расширения), без служебных. */
    public function existingRids(string $lang): array
    {
        $out = [];
        foreach (glob($this->basePath . \MpcServices\Handlers\Support\PathName::base($lang) . '/*.inc.php') ?: [] as $f) {
            $rid = \MpcServices\Handlers\Support\PathName::base($f, '.inc.php');
            if (!in_array($rid, self::SYSTEM_RIDS, true)) {
                $out[] = $rid;
            }
        }
        return $out;
    }

    /** Языки (каталоги) хранилища. */
    public function languages(): array
    {
        $out = [];
        foreach (glob($this->basePath . '*', GLOB_ONLYDIR) ?: [] as $d) {
            $name = \MpcServices\Handlers\Support\PathName::base($d);
            if (preg_match('/^[a-z]{2,8}(-[a-z]{2,8})?$/i', $name)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * Выполнить работу под общей блокировкой писателей. Вложенные вызовы
     * переиспользуют уже взятую блокировку (иначе apply внутри withLock
     * подвесил бы сам себя).
     *
     * @param callable $fn fn(LexiconStore $store): mixed
     * @return mixed результат $fn
     */
    public function withLock(callable $fn)
    {
        $this->acquire();
        try {
            return $fn($this);
        } finally {
            $this->release();
        }
    }

    /**
     * Применить план {@see LexiconMerge}. Внутри блокировки значения читаются
     * заново и сверяются с `current` из плана; несовпадение — `stale`, запись
     * не делается.
     *
     * Две фазы намеренно разделены. Сначала СВЕРЯЕТСЯ ВЕСЬ набор и в памяти
     * собирается будущее содержимое каждого файла, и только потом идёт запись.
     * Поэтому в атомарном режиме (`atomic`, релизная доставка) устаревшая
     * операция останавливает набор целиком: страница не получает половину
     * своих ключей. Если запись всё же оборвалась на середине набора, уже
     * записанные файлы возвращаются к значениям, прочитанным в первой фазе.
     *
     * @param array $ops  операции плана (write/clear/noop/skip/conflict)
     * @param array $opts ['backup' => SnapshotStore|null, 'tag' => string, 'atomic' => bool]
     * @return array{applied:int,cleared:int,stale:array,failed:array,backup:string,touched:array,aborted:bool,rolledBack:array}
     */
    public function apply(array $ops, array $opts = []): array
    {
        return $this->withLock(function () use ($ops, $opts): array {
            $atomic = !empty($opts['atomic']);
            $result = [
                'applied' => 0, 'cleared' => 0,
                'stale' => [], 'failed' => [], 'backup' => '', 'touched' => [],
                // Реально записанные операции: по ним вызывающий обновляет
                // сопутствующие реестры (непереведённое, кандидаты на удаление).
                'appliedOps' => [],
                // Набор остановлен до записи (атомарный режим).
                'aborted' => false,
                // Файлы, возвращённые к исходному состоянию после сбоя записи.
                'rolledBack' => [],
            ];

            // Группируем по файлу: один файл переписывается один раз.
            $byFile = [];
            foreach ($ops as $op) {
                $action = (string)($op['action'] ?? '');
                if ($action !== LexiconMerge::WRITE && $action !== LexiconMerge::CLEAR) {
                    continue;
                }
                $byFile[(string)$op['lang']][(string)$op['rid']][] = $op;
            }
            if (empty($byFile)) {
                return $result;
            }

            // Фаза 1: сверка всего набора и подготовка содержимого файлов.
            $before  = [];
            $planned = [];
            foreach ($byFile as $lang => $byRid) {
                foreach ($byRid as $rid => $fileOps) {
                    WorkbookLimits::checkRoom();
                    $kv = $this->read((string)$lang, (string)$rid);
                    $before[(string)$lang][(string)$rid] = $kv;
                    $dirty = false;
                    $fileAppliedOps = [];

                    foreach ($fileOps as $op) {
                        $key      = (string)$op['key'];
                        $expected = array_key_exists('current', $op) ? $op['current'] : null;
                        $actual   = array_key_exists($key, $kv) ? (string)$kv[$key] : null;

                        if ($actual !== ($expected === null ? null : (string)$expected)) {
                            // Кто-то записал между планированием и применением.
                            $result['stale'][] = $op + ['actual' => $actual];
                            continue;
                        }

                        if ((string)$op['action'] === LexiconMerge::CLEAR) {
                            unset($kv[$key]);
                        } else {
                            $kv[$key] = $this->sanitize((string)$op['desired']);
                        }
                        $fileAppliedOps[] = $op;
                        $dirty = true;
                    }

                    if ($dirty) {
                        $planned[(string)$lang][(string)$rid] = ['kv' => $kv, 'ops' => $fileAppliedOps];
                    }
                }
            }

            // Устаревшая операция в атомарном режиме = не пишем НИЧЕГО.
            if ($atomic && !empty($result['stale'])) {
                $result['aborted'] = true;
                return $result;
            }
            if (empty($planned)) {
                return $result;
            }

            $backup = '';
            $store  = $opts['backup'] ?? null;
            if ($store instanceof SnapshotStore) {
                // Бэкап затронутых файлов ДО записи: единственный способ вернуть
                // словарь, если применение оборвётся на середине набора.
                $backup = $store->backupDir((string)($opts['tag'] ?? 'apply'));
                foreach ($planned as $lang => $byRid) {
                    foreach ($byRid as $rid => $_) {
                        $store->backupFile($backup, (string)$lang, (string)$rid, $before[$lang][$rid]);
                    }
                }
            }
            $done = $this->commit(
                array_map(static fn(array $byRid): array => array_map(static fn(array $file): array => $file['kv'], $byRid), $planned),
                static fn(string $lang, string $rid): array => $before[$lang][$rid]
            );
            $result['backup'] = $backup;
            $result = array_merge($result, $done);
            if ($done['failed'] !== []) {
                $result['aborted'] = true;
                return $result;
            }
            foreach ($planned as $byRid) {
                foreach ($byRid as $file) {
                    foreach ($file['ops'] as $op) {
                        $result[(string)$op['action'] === LexiconMerge::CLEAR ? 'cleared' : 'applied']++;
                        $result['appliedOps'][] = $op;
                    }
                }
            }
            return $result;
        });
    }

    /**
     * Записать готовое содержимое файлов: все или ни одного. Первый же сбой
     * возвращает уже записанное в этом вызове.
     *
     * @param array $planned lang => rid => key => value — новое содержимое
     * @param callable $before fn(string $lang, string $rid): array — прежнее содержимое
     * @return array{touched:array,failed:array,rolledBack:array}
     */
    public function commit(array $planned, callable $before): array
    {
        $result = ['touched' => [], 'failed' => [], 'rolledBack' => []];
        // Дальше память кончиться не должна: файлы уже начнут меняться.
        $largest = 0;
        foreach ($planned as $byRid) {
            foreach ($byRid as $kv) {
                $largest = max($largest, self::sizeOf($kv));
            }
        }
        WorkbookLimits::checkRoom(5 * $largest);

        foreach ($planned as $lang => $byRid) {
            foreach ($byRid as $rid => $kv) {
                if ($this->write((string)$lang, (string)$rid, $kv)) {
                    $result['touched'][] = $lang . '/' . $rid;
                    continue;
                }
                $result['failed'][] = $lang . '/' . $rid;
                foreach ($result['touched'] as $address) {
                    [$tLang, $tRid] = explode('/', $address, 2);
                    if ($this->write($tLang, $tRid, $before($tLang, $tRid))) {
                        $result['rolledBack'][] = $address;
                    }
                }
                $result['touched'] = [];
                return $result;
            }
        }
        return $result;
    }

    /** Длина текста словаря, байт. */
    private static function sizeOf(array $kv): int
    {
        $size = 0;
        foreach ($kv as $key => $value) {
            $size += strlen((string)$key) + strlen((string)$value) + 32;
        }
        return $size;
    }

    /**
     * Записать файл целиком. Атомарно: temp в том же каталоге + rename, чтобы
     * читатель (в том числе MODX, который include-ит файл) не увидел обрезанное
     * содержимое. Пустой набор — файл удаляется.
     */
    public function write(string $lang, string $rid, array $kv): bool
    {
        $path = $this->path($lang, $rid);
        $dir  = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        if (empty($kv)) {
            return is_file($path) ? @unlink($path) : true;
        }

        ksort($kv);
        $content = '<?php' . PHP_EOL;
        foreach ($kv as $k => $v) {
            // var_export ключа И значения — синтаксически корректный PHP-литерал
            // при любых кавычках и бэкслешах, плюс защита от инъекции через ключ.
            $content .= '$_lang[' . var_export((string)$k, true) . '] = '
                . var_export((string)$v, true) . ';' . PHP_EOL;
        }

        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        // Права каталога снимаются извне (сбой диска, чужой chmod) — падать
        // предупреждением нельзя: вызывающий обязан увидеть false и откатиться.
        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        @chmod($path, 0664);
        // Кэш словарей соберут сразу после записи — он не должен взять прежний байт-код.
        self::forgetCompiled($path);
        return true;
    }

    /** Значения ключей файла в виде lang=>rid=>kv для набора операций плана. */
    public function currentFor(array $ops): array
    {
        $out = [];
        foreach ($ops as $op) {
            $lang = (string)($op['lang'] ?? '');
            $rid  = (string)($op['rid'] ?? '');
            if ($lang === '' || $rid === '' || isset($out[$lang][$rid])) {
                continue;
            }
            $out[$lang][$rid] = $this->read($lang, $rid);
        }
        return $out;
    }

    public function sanitize(string $value): string
    {
        return $this->sanitizer === null ? $value : (string)call_user_func($this->sanitizer, $value);
    }

    private function acquire(): void
    {
        if ($this->lockDepth > 0) {
            $this->lockDepth++;
            return;
        }
        if (!is_dir($this->basePath) && !mkdir($this->basePath, 0755, true) && !is_dir($this->basePath)) {
            throw new \RuntimeException('Не создан каталог блокировки лексиконов: ' . $this->basePath);
        }
        $h = fopen($this->basePath . self::LOCK_FILE, 'c');
        if ($h === false) {
            throw new \RuntimeException('Не открыт lock-файл лексиконов');
        }
        if (!flock($h, LOCK_EX)) {
            fclose($h);
            throw new \RuntimeException('Не взята блокировка лексиконов');
        }
        $this->lockHandle = $h;
        $this->lockDepth = 1;
    }

    private function release(): void
    {
        if (--$this->lockDepth > 0) {
            return;
        }
        $this->lockDepth = 0;
        if (is_resource($this->lockHandle)) {
            flock($this->lockHandle, LOCK_UN);
            fclose($this->lockHandle);
        }
        $this->lockHandle = null;
    }
}
