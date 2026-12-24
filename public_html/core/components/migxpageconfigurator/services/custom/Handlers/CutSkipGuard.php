<?php

namespace MpcServices\Handlers;

use MpcServices\Handlers\Support\CutFingerprint;
use MpcServices\Handlers\Support\PathName;
use MpcServices\Helpers\Logging;
use MpcServices\Mpc;

/**
 * Решение «можно ли пропустить нарезку при сохранении ресурса» (#2611-676).
 *
 * Результат `Mpc::handleFile` в плагине (fromPlugin, updContent=false) определяют:
 *  - HTML-файл типа и его секции (Grabber/Cutter читают файл; Cutter пишет чанки секций);
 *  - ресурс-ТИП (Grabber пишет в него file_name и mpc_config, Render рендерит его в parsed),
 *    шаблон, привязки/определения TV, migxConfig секций, mpc_config страницы статичных блоков;
 *  - mpc_config самого ресурса (какие секции статичны) и словари ресурса/типа/статики;
 *  - настройки mpc_* и сам код пакета.
 * Остальные поля сохраняемого ресурса (menutitle, content, TV кроме mpc_config) Grabber не
 * читает — их правка отпечаток не меняет. Любая неуверенность или сбой чтения — '' (резать).
 */
class CutSkipGuard
{
    /** Поля, меняющиеся при каждом save() и не влияющие на результат. */
    private const VOLATILE = [
        'editedon', 'editedby', 'createdon', 'createdby', 'publishedon', 'publishedby',
        'deletedon', 'deletedby', 'pub_date', 'unpub_date',
    ];

    private \modX $modx;
    private Mpc $Mpc;
    private Logging $logging;
    private string $parsedDir;

    public function __construct(\modX $modx, Mpc $Mpc)
    {
        $this->modx = $modx;
        $this->Mpc = $Mpc;
        $this->logging = new Logging($modx);
        $this->parsedDir = $this->elementsPath() . (string)$modx->getOption('mpc_path_to_dist', null, 'parsed/');
    }

    public function enabled(): bool
    {
        return (bool)(int)$this->modx->getOption('mpc_skip_unchanged_cut', null, 1)
            && !$this->modx->getOption('mpc_dev_mode', null, false);
    }

    /** Совпадает ли текущий отпечаток с сохранённым после прошлой нарезки. */
    public function isUnchanged(int $rid, string $current): bool
    {
        return CutFingerprint::matches(CutFingerprint::read(CutFingerprint::path($this->parsedDir, $rid)), $current);
    }

    public function store(int $rid, string $fingerprint): void
    {
        CutFingerprint::write($this->parsedDir, $rid, $fingerprint);
    }

    public function logSkip(int $rid, string $fileName): void
    {
        $this->logging->write(__METHOD__, 'пропуск нарезки: данные не менялись', ['resource' => $rid, 'file' => $fileName]);
    }

    /**
     * @return string отпечаток или '' — «не уверены, режем как раньше»
     */
    public function fingerprint(\modResource $resource, \modResource $type, string $fileName): string
    {
        try {
            $html = $this->Mpc->grabber->getFileContent($fileName);
            if ($html === '' || !CutFingerprint::hasTemplateHeader($html)) {
                return '';
            }
            $g = $this->Mpc->grabber->properties;
            $rid = (int)$resource->get('id');
            $typeId = (int)$type->get('id');
            $templateId = (int)$resource->get('template');
            $sbpId = (int)$g['staticBlocksPageId'];

            $sectionsDir = $this->elementsPath() . $g['pathToSections'];
            $names = CutFingerprint::sectionNames($html);
            $sectionFiles = [];
            foreach ($names as $name) {
                $sectionFiles[] = $sectionsDir . $name . $g['extension'];
                $sectionFiles[] = $sectionsDir . $name . '_unstatic' . $g['extension'];
            }
            $migxNames = array_merge($names, [(string)$g['baseSectionName'], (string)$g['commonConfigTvName']]);

            $inputs = [
                'schema' => CutFingerprint::SCHEMA,
                'code' => $this->codeStamp(),
                'context' => (string)$resource->get('context_key'),
                'settings' => $this->settings(),
                'file' => [$fileName, sha1($html)],
                'files' => $this->relative(CutFingerprint::fileHashes(array_merge(
                    $sectionFiles,
                    [$this->settingFile('mpc_exclude_lexicons_filename', 'components/migxpageconfigurator/services/exclude_lexicons.inc.php')],
                    $this->wrapperFile($templateId)
                ))),
                'resource' => [
                    'id' => $rid,
                    'template' => $templateId,
                    'parent' => (int)$resource->get('parent'),
                    'class_key' => (string)$resource->get('class_key'),
                    'alias' => (string)$resource->get('alias'),
                    'config' => $this->tvValueByName($rid, (string)$g['commonConfigTvName']),
                ],
                'type' => [$this->row('modResource', 'id', $typeId), $this->row('mpcTypeData', 'id', $typeId), $this->tvValues($typeId)],
                'sbp' => $this->tvValues($sbpId),
                'contacts' => $this->tvValues((int)$g['contactsPageId']),
                'template' => [
                    $this->row('modTemplate', 'id', $templateId),
                    $this->column('modTemplateVarTemplate', 'tmplvarid', 'templateid', $templateId),
                ],
                'tvdefs' => $this->rowsIn('modTemplateVar', 'name', CutFingerprint::tvNames($html)),
                'migx' => $this->rowsIn('migxConfig', 'name', $migxNames),
                'lexicons' => $this->lexiconHashes($rid, $typeId, $g),
            ];
            return CutFingerprint::compute($inputs);
        } catch (\Throwable $e) {
            $this->logging->write(__METHOD__, 'отпечаток не построен: ' . $e->getMessage(), [], false, Logging::WARN);
            return '';
        }
    }

    private function elementsPath(): string
    {
        return (string)$this->Mpc->grabber->properties['pdotoolsElementsPath'];
    }

    /** Версия кода пакета: mtime файлов обработчиков (смена пакета — новый отпечаток). */
    private function codeStamp(): string
    {
        $stamp = [];
        foreach (['', 'Grabber/', 'Cutter/', 'Support/'] as $sub) {
            foreach ((array)glob(__DIR__ . '/' . $sub . '*.php') as $file) {
                $stamp[] = basename($file) . ':' . filemtime($file);
            }
        }
        return sha1(implode('|', $stamp));
    }

    private function settings(): array
    {
        $out = ['pdotools_elements_path' => $this->modx->getOption('pdotools_elements_path')];
        foreach ((array)$this->modx->config as $key => $value) {
            if (strpos((string)$key, 'mpc_') === 0) {
                $out[$key] = is_scalar($value) || $value === null ? $value : json_encode($value);
            }
        }
        return $out;
    }

    private function settingFile(string $option, string $default): string
    {
        return $this->Mpc->grabber->properties['corePath'] . (string)$this->modx->getOption($option, null, $default);
    }

    /** Файл-обёртка шаблона из description `@FILE sections/wrapper.tpl` (Render кладёт её в parsed). */
    private function wrapperFile(int $templateId): array
    {
        $row = $this->row('modTemplate', 'id', $templateId);
        if (preg_match('/^@FILE\s+(\S+)/', (string)($row['description'] ?? ''), $m) && strpos($m[1], '..') === false) {
            return [$this->elementsPath() . $m[1]];
        }
        return [];
    }

    /** Хеши словарей ресурса, типа и статики — их читает и переписывает manageResourceLexicons. */
    private function lexiconHashes(int $rid, int $typeId, array $g): array
    {
        if (empty($g['useLexicons'])) {
            return [];
        }
        $base = (string)$g['basePathToLexiconFile'];
        $paths = [];
        foreach ([$this->Mpc->grabber->getResourceIdentifierById($rid), $this->Mpc->grabber->getResourceIdentifierById($typeId), (string)$g['staticBlocksPageLexiconFilename']] as $id) {
            $paths[] = $base . PathName::base((string)$id) . '.inc.php';
        }
        return $this->relative(CutFingerprint::fileHashes($paths));
    }

    /** Ключи — пути; от абсолютного префикса отпечаток зависеть не должен (переезд сайта). */
    private function relative(array $hashes): array
    {
        $core = (string)$this->Mpc->grabber->properties['corePath'];
        $out = [];
        foreach ($hashes as $path => $hash) {
            $out[$core !== '' && strpos($path, $core) === 0 ? substr($path, strlen($core)) : $path] = $hash;
        }
        return $out;
    }

    // ---- чтение из БД напрямую: объектный кэш xPDO отдал бы устаревшие экземпляры ----

    private function fetch(string $sql, array $params): array
    {
        $stmt = $this->modx->prepare($sql);
        if (!$stmt || !$stmt->execute($params)) {
            throw new \RuntimeException('query failed');
        }
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function row(string $class, string $pk, int $id): array
    {
        $rows = $this->fetch('SELECT * FROM ' . $this->modx->getTableName($class) . " WHERE `$pk` = ?", [$id]);
        return array_diff_key($rows[0] ?? [], array_flip(self::VOLATILE));
    }

    private function rowsIn(string $class, string $field, array $values): array
    {
        if (!$values) {
            return [];
        }
        $in = implode(',', array_fill(0, count($values), '?'));
        $out = [];
        foreach ($this->fetch('SELECT * FROM ' . $this->modx->getTableName($class) . " WHERE `$field` IN ($in)", array_values($values)) as $row) {
            $out[(string)$row[$field]] = array_diff_key($row, array_flip(self::VOLATILE));
        }
        return $out;
    }

    private function column(string $class, string $select, string $where, int $id): array
    {
        $values = array_column(
            $this->fetch("SELECT `$select` FROM " . $this->modx->getTableName($class) . " WHERE `$where` = ?", [$id]),
            $select
        );
        sort($values);
        return $values;
    }

    /** Все TV ресурса: tmplvarid → sha1(value). */
    private function tvValues(int $rid): array
    {
        $out = [];
        foreach ($this->fetch('SELECT tmplvarid, value FROM ' . $this->modx->getTableName('modTemplateVarResource') . ' WHERE contentid = ?', [$rid]) as $row) {
            $out[(string)$row['tmplvarid']] = sha1((string)$row['value']);
        }
        return $out;
    }

    private function tvValueByName(int $rid, string $tvName): string
    {
        $rows = $this->fetch(
            'SELECT v.value FROM ' . $this->modx->getTableName('modTemplateVarResource') . ' v JOIN '
            . $this->modx->getTableName('modTemplateVar') . ' t ON v.tmplvarid = t.id WHERE t.name = ? AND v.contentid = ?',
            [$tvName, $rid]
        );
        return sha1((string)($rows[0]['value'] ?? ''));
    }
}
