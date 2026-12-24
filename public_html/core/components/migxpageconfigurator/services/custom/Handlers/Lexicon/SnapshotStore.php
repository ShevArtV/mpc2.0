<?php

namespace MpcServices\Handlers\Lexicon;

use MpcServices\Handlers\Support\Dir;
use MpcServices\Handlers\Support\PathName;

/**
 * Хранилище снимков лексиконов: неизменяемая копия того, что ушло менеджеру в
 * XLSX. Снимок — база трёхстороннего сравнения при импорте ({@see LexiconMerge}):
 * без него импорт не может отличить «менеджер изменил ячейку» от «ячейка просто
 * старая», и старый файл затирает свежие правки на сервере.
 *
 * Формат файла `<base>/<snapshot_id>.json`:
 *   {
 *     "snapshot_id": "snp_…", "format_version": 1,
 *     "exported_at": "2026-09-09T12:00:00+03:00", "created_by": 12,
 *     "scope": {"mode": "exportallinone", "rids": [...], "langs": [...]},
 *     "entries": {"<rid>": {"<lang>": {"<key>": "значение"|null}}}
 *   }
 *
 * `null` в entries — «ключа в этом языке НЕ БЫЛО» (осознанно отличается от
 * пустой строки: карточка требует различать отсутствие, пустоту и очистку).
 *
 * Хранилище живёт под `core/` (вне публичной выдачи) и дополнительно закрыто
 * `index.php` + `.htaccess` на случай нестандартного webroot. Идентификатор
 * снимка авторизацией НЕ является: права проверяет процессор, а область
 * (ресурсы/языки) сверяется по полю scope.
 *
 * PURE file-IO, без modX — юнит-тестируемо.
 */
class SnapshotStore
{
    /** Версия формата снимка. Растёт при несовместимом изменении структуры. */
    public const FORMAT_VERSION = 1;

    /** Срок жизни снимка по умолчанию, суток. */
    public const DEFAULT_TTL_DAYS = 30;

    /** Идентификатор снимка: только он допускается в имени файла. */
    private const ID_PATTERN = '/^snp_[a-f0-9]{24}$/';

    private string $basePath;

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '/') . '/';
    }

    /** Каталог снимков (создаётся при первой записи). */
    public function basePath(): string
    {
        return $this->basePath;
    }

    /**
     * Сохранить снимок выгруженных записей.
     *
     * @param array $entries rid => lang => key => value|null
     * @param array $scope   ['mode'=>string, 'rids'=>string[], 'langs'=>string[]]
     * @return string snapshot_id
     */
    public function create(array $entries, array $scope = [], ?int $userId = null): string
    {
        $id = 'snp_' . bin2hex(random_bytes(12));
        $payload = [
            'snapshot_id'    => $id,
            'format_version' => self::FORMAT_VERSION,
            'exported_at'    => date('c'),
            'created_by'     => $userId,
            'scope'          => [
                'mode'  => (string)($scope['mode'] ?? ''),
                'rids'  => array_values(array_map('strval', (array)($scope['rids'] ?? []))),
                'langs' => array_values(array_map('strval', (array)($scope['langs'] ?? []))),
            ],
        ];

        $this->ensureDir();
        SnapshotFile::write($this->basePath . $id . '.json', $payload, $entries);
        return $id;
    }

    /** Снимок целиком. null — нет такого, битый или чужой формат. */
    public function load(string $id): ?array
    {
        $file = $this->open($id);
        return $file === null ? null : $file->meta + ['entries' => $file->entries()];
    }

    /** Снимок для чтения по одному словарю. null — как у {@see self::load}. */
    public function open(string $id): ?SnapshotFile
    {
        $file = preg_match(self::ID_PATTERN, $id) ? SnapshotFile::open($this->basePath . $id . '.json') : null;
        // чужая/будущая версия формата — слепой импорт запрещён
        return $file !== null && (int)($file->meta['format_version'] ?? 0) === self::FORMAT_VERSION ? $file : null;
    }

    /** Есть ли пригодный снимок (без разбора содержимого вызывающим). */
    public function exists(string $id): bool
    {
        return $this->open($id) !== null;
    }

    /**
     * Причина отказа для непригодного снимка: 'unknown' (нет файла/битый),
     * 'format' (не та версия формата), '' — снимок в порядке.
     */
    public function reject(string $id): string
    {
        $file = preg_match(self::ID_PATTERN, $id) ? SnapshotFile::open($this->basePath . $id . '.json') : null;
        if ($file === null) {
            return 'unknown';
        }
        return (int)($file->meta['format_version'] ?? 0) === self::FORMAT_VERSION ? '' : 'format';
    }

    /** Удалить снимок. */
    public function delete(string $id): void
    {
        if (preg_match(self::ID_PATTERN, $id) && is_file($this->basePath . $id . '.json')) {
            unlink($this->basePath . $id . '.json');
        }
    }

    /**
     * Удалить снимки старше TTL. Зовётся при создании нового снимка, чтобы
     * каталог не рос вечно (тот же приём, что в ExportStreamer).
     *
     * @return int сколько файлов удалено
     */
    public function sweep(int $ttlDays = self::DEFAULT_TTL_DAYS): int
    {
        if (!is_dir($this->basePath)) {
            return 0;
        }
        $deadline = time() - max(1, $ttlDays) * 86400;
        $n = 0;
        foreach (glob($this->basePath . 'snp_*.json') ?: [] as $f) {
            if (@filemtime($f) < $deadline && @unlink($f)) {
                $n++;
            }
        }
        foreach (glob($this->basePath . 'backup-*', GLOB_ONLYDIR) ?: [] as $d) {
            if (@filemtime($d) < $deadline) {
                $this->rmdirRecursive($d);
                $n++;
            }
        }
        return $n;
    }

    /**
     * Каталог бэкапа перед разрушающей операцией: `<base>/backup-<tag>-<дата>/`.
     * Файлы в него кладёт {@see self::backupFile}, убирает sweep по возрасту.
     */
    public function backupDir(string $tag): string
    {
        $tag = preg_replace('/[^a-z0-9_-]+/i', '-', $tag) ?: 'prune';
        $this->ensureDir();
        return $this->basePath . 'backup-' . $tag . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '/';
    }

    /** Копия одного словаря: `<каталог бэкапа>/<lang>/<rid>.json`. */
    public function backupFile(string $dir, string $lang, string $rid, array $kv): void
    {
        $target = $this->backupPath($dir, $lang, $rid);
        Dir::make(dirname($target));
        $json = json_encode($kv, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($json === false || file_put_contents($target, $json, LOCK_EX) === false) {
            throw new \RuntimeException('Не записан бэкап лексикона: ' . $target);
        }
    }

    /** Прежнее содержимое словаря из бэкапа. */
    public function backupOf(string $dir, string $lang, string $rid): array
    {
        return (array)json_decode((string)file_get_contents($this->backupPath($dir, $lang, $rid)), true);
    }

    private function backupPath(string $dir, string $lang, string $rid): string
    {
        return $dir . PathName::base($lang) . '/' . PathName::base($rid) . '.json';
    }

    /** Создать каталог хранилища и закрыть его от прямой отдачи. */
    private function ensureDir(): void
    {
        if (!is_dir($this->basePath)) {
            if (!mkdir($this->basePath, 0755, true) && !is_dir($this->basePath)) {
                throw new \RuntimeException('Не создан каталог снимков: ' . $this->basePath);
            }
        }
        // Снимки содержат тексты витрины целиком; каталог лежит под core/, но
        // на нестандартном webroot core бывает доступен — закрываемся сами.
        if (!is_file($this->basePath . 'index.php')) {
            if (file_put_contents($this->basePath . 'index.php', "<?php\n// silence is golden\n") === false) {
                throw new \RuntimeException('Не закрыт каталог снимков');
            }
        }
        if (!is_file($this->basePath . '.htaccess')) {
            if (file_put_contents($this->basePath . '.htaccess', "Deny from all\nRequire all denied\n") === false) {
                throw new \RuntimeException('Не закрыт каталог снимков');
            }
        }
    }

    private function rmdirRecursive(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . '/' . $item;
            is_dir($p) ? $this->rmdirRecursive($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
