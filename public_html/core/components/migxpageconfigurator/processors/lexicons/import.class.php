<?php
/**
 * Импорт лексиконов из XLSX/ZIP — двухфазный (preview → apply), НЕ зависит от
 * имени загружаемого файла: целевой ресурс определяется по скрытому листу-
 * манифесту `__mpc` (точная карта «вкладка → файл лексикона»), а при его
 * отсутствии — по имени ВКЛАДКИ (LexiconImport::resolveTarget: имя длиннее 31
 * символа Excel не хранит). Понимает формат all-in-one (колонка «Контекст»
 * + lexicon_key + языки) и старый (lexicon_key первой колонкой, листы
 * Resource/Static). Колонка ключа/языков ищется по заголовкам, а не по позиции.
 *
 *  - mode=preview: сохраняет загрузку во временный файл (token), разбирает,
 *    отдаёт план (вкладка→ресурс, что будет записано, что ждёт решения);
 *  - mode=apply: по token + выбранным вкладкам (с ремапом) применяет план,
 *    снимает переведённое с pending-реестра, чистит temp, сбрасывает кэш.
 *
 * Импорт ТРЁХСТОРОННИЙ: книга сравнивается со снимком, сделанным при экспорте
 * (скрытый лист `_meta` → snapshot_id), и с текущим состоянием файлов
 * ({@see \MpcServices\Handlers\Lexicon\LexiconMerge}). Ячейка, которую менеджер
 * не менял, не пишется вовсе, поэтому старая выгрузка больше не откатывает
 * чужие правки; расхождение показывается конфликтом. Книга без пригодного
 * снимка не импортируется — предлагается сделать свежий экспорт.
 */
class MigxpageconfiguratorLexiconsImportProcessor extends modProcessor
{
    /**
     * Массовый импорт словаря — пишущая операция: требуется mpc_lexicon_manage.
     * Одного mpc_view (право «посмотреть словарь») недостаточно: импорт
     * заливает тексты витрины разом по всему сайту.
     * Коннектор проверяет лишь сессию.
     */
    public function checkPermissions()
    {
        /* save_document — второй уровень: импорт меняет тексты сразу по всему
           сайту, поэтому одного «можно писать в словарь» мало, нужно и общее
           право сохранять контент. Правку одного ключа (updatekey) это условие
           намеренно не затрагивает. */
        return $this->modx->hasPermission('mpc_lexicon_manage')
            && $this->modx->hasPermission('save_document');
    }

    private string $lexiconBase = '';
    private string $defaultLang = 'ru';
    private string $staticFile  = 'static';
    private string $allowedTags = '';
    private bool   $allowModxTags = false;
    /** @var \MpcServices\Handlers\Lexicon\LexiconBatchService|null */
    private $service = null;
    /** Загруженная книга; пусто — удалять нечего. */
    private string $stored = '';
    /** Освобождается при нехватке памяти, чтобы хватило на ответ. */
    private ?string $spare = null;

    public function process()
    {
        $this->modx->lexicon->load('migxpageconfigurator:default');

        $corePath = $this->modx->getOption('migxpageconfigurator_core_path', null,
            $this->modx->getOption('core_path') . 'components/migxpageconfigurator/');
        require_once $corePath . 'services/vendor/autoload.php';

        $this->lexiconBase   = $this->modx->getOption('core_path')
            . $this->modx->getOption('mpc_lexicon_path', null, 'components/migxpageconfigurator/lexicon/');
        $this->defaultLang   = \MpcServices\Handlers\Support\Languages::byDefault((string)$this->modx->getOption('mpc_default_language', null, 'ru'));
        $this->staticFile    = $this->modx->getOption('mpc_static_blocks_page_lexicon_filename', null, 'static');
        $this->allowedTags   = trim($this->modx->getOption('mpc_allowed_tags', null, ''));
        $this->allowModxTags = (bool)$this->modx->getOption('mpc_allow_modx_tags', null, false);

        \MpcServices\Handlers\Support\Texts::useModx($this->modx);
        $this->answerFatal();
        if (function_exists('set_time_limit')) {
            @set_time_limit(60);
        }
        try {
            $result = $this->getProperty('mode', 'preview') === 'apply' ? $this->doApply() : $this->doPreview();
        } catch (\MpcServices\Handlers\Lexicon\WorkbookRejected $e) {
            $result = $this->failure($e->getMessage());
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, '[MIGXPageConfigurator] Импорт словарей: ' . get_class($e) . ': '
                . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
            $result = $this->failure($this->modx->lexicon('mpc_err_cannot_read_file'));
        }
        $this->spare = null;
        $this->dropStored();
        return $result;
    }

    /** Нехватку памяти и времени перехватить нельзя: ответ отдаётся при завершении процесса. */
    private function answerFatal(): void
    {
        $this->spare = str_repeat(' ', 262144);
        // Текст готовится заранее: после нехватки памяти словарь уже не загрузить.
        $tooBig = \MpcServices\Handlers\Support\Texts::get('mpc_book_rejected', ['reason' => \MpcServices\Handlers\Support\Texts::get('mpc_book_too_big')]);
        register_shutdown_function(function () use ($tooBig): void {
            $error = error_get_last();
            if ($this->spare === null || !$error || !($error['type'] & (E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR))) {
                return;
            }
            $this->spare = null;
            $this->dropStored();
            if (headers_sent()) {
                return;
            }
            while (ob_get_level() > 0 && @ob_end_clean()) {
                continue;
            }
            http_response_code(200);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'success' => false,
                'message' => $tooBig,
                'total' => 0, 'data' => [], 'object' => [],
            ], JSON_UNESCAPED_UNICODE);
        });
    }

    private function dropStored(): void
    {
        if ($this->stored !== '') {
            @unlink($this->stored);
            $this->stored = '';
        }
    }

    private function read(string $stored): array
    {
        return \MpcServices\Handlers\Lexicon\WorkbookReader::read($stored, $this->tmpDir(), $this->maxMb());
    }

    private function maxMb(): int
    {
        return (int)$this->modx->getOption('mpc_import_max_mb', null, 20);
    }

    // ---------------------------------------------------------------- preview

    private function doPreview()
    {
        if (empty($_FILES['file']['tmp_name'])) {
            return $this->failure($this->modx->lexicon('mpc_err_no_file'));
        }
        $originalName = \MpcServices\Handlers\Support\PathName::base((string)($_FILES['file']['name'] ?? ''));
        $ext = preg_match('/\.zip$/i', $originalName) ? 'zip'
             : (preg_match('/\.xlsx$/i', $originalName) ? 'xlsx' : '');
        if ($ext === '') {
            return $this->failure($this->modx->lexicon('mpc_err_invalid_filetype'));
        }

        $tmpDir = $this->tmpDir();
        $this->gcTmp($tmpDir);
        // Имя = единственный барьер к загруженному файлу в core/cache (под
        // webroot). uniqid() предсказуем по microtime → перебираем; берём
        // криптослучайный токен. Формат imp_<hex> проходит regex в doApply.
        $token  = 'imp_' . bin2hex(random_bytes(16));
        $stored = $this->stored = $tmpDir . $token . '.' . $ext;
        if (!@move_uploaded_file($_FILES['file']['tmp_name'], $stored)) {
            // Настоящая загрузка с упавшим move (диск/права) → ошибка, а не
            // тихий copy в обход is_uploaded_file. copy-фолбэк — только для
            // не-HTTP/тестового контекста (tmp_name не является uploaded-файлом).
            if (is_uploaded_file($_FILES['file']['tmp_name'])) {
                return $this->failure($this->modx->lexicon('mpc_err_cannot_read_file'));
            }
            @copy($_FILES['file']['tmp_name'], $stored);
        }

        $sheets = $this->read($stored);

        // Паспорт выгрузки: без снимка сравнить три стороны нечем, и импорт
        // превратился бы в слепую перезапись — ровно то, из-за чего старый
        // Excel затирал свежие правки менеджера.
        $snapshotId = \MpcServices\Handlers\Lexicon\LexiconBatchService::snapshotIdFrom($sheets);
        $reject     = $this->service()->snapshots()->reject($snapshotId);
        if ($snapshotId === '' || $reject !== '') {
            return $this->failure(\MpcServices\Handlers\Lexicon\LexiconBatchService::snapshotErrorText($snapshotId === '' ? 'no-snapshot' : $reject));
        }

        $sheetsPlan = $this->service()->sheetPlan($sheets);
        unset($sheets);
        $desired    = $this->service()->desiredFromPlan($sheetsPlan, null);

        $result = $this->service()->planImport($desired, $snapshotId, true);
        if ($result['error'] !== '') {
            return $this->failure(\MpcServices\Handlers\Lexicon\LexiconBatchService::snapshotErrorText($result['error']));
        }

        $byRid = $result['byRid'];
        $plan  = [];
        foreach ($sheetsPlan as $sp) {
            $stats = $byRid[$sp['target']] ?? [];
            $plan[] = [
                'id'         => $sp['id'],
                'file'       => $sp['file'],
                'sheet'      => $sp['sheet'],
                'target'     => $sp['target'],
                'recognized' => $sp['target'] !== '',
                'langs'      => implode(',', $sp['langs']),
                'keys'       => count($sp['data']),
                // Что реально произойдёт, а не абстрактный diff: сколько строк
                // будет записано, сколько уже совпадает, сколько ждёт решения.
                'apply'      => (int)($stats[\MpcServices\Handlers\Lexicon\LexiconMerge::WRITE] ?? 0),
                'clear'      => (int)($stats[\MpcServices\Handlers\Lexicon\LexiconMerge::CLEAR] ?? 0),
                'noop'       => (int)($stats[\MpcServices\Handlers\Lexicon\LexiconMerge::NOOP] ?? 0),
                'skip'       => (int)($stats[\MpcServices\Handlers\Lexicon\LexiconMerge::SKIP] ?? 0),
                'conflicts'  => (int)($stats[\MpcServices\Handlers\Lexicon\LexiconMerge::CONFLICT] ?? 0),
            ];
        }

        if (empty($plan)) {
            \MpcServices\Handlers\Lexicon\WorkbookLimits::fail('no_rows');
        }

        $preview = [
            'token'     => $token . '.' . $ext,
            'plan'      => $plan,
            'summary'   => $result['summary'],
            'conflicts' => $this->conflictRows($result['conflicts']),
            'snapshot'  => $result['snapshot'],
            'resources' => $this->resourcesWithTitles($this->service()->store()->existingRids($this->defaultLang)),
        ];
        $this->stored = ''; // книга нужна для применения
        return $this->success('', $preview);
    }

    /**
     * Ресурсы для combo ремапа: [{rid, label}] где label = «rid — Заголовок».
     * Заголовок берём по нормализованному filename-field (id/alias/uri) +
     * mpc_cmp_resource_label_field. Нет ресурса (static/контакты) → label = rid.
     */
    private function resourcesWithTitles(array $rids): array
    {
        $field = \MpcServices\Handlers\Grabber\LexiconManager::normalizeFilenameField(
            $this->modx->getOption('mpc_lexicon_filename_field', null, 'id')
        );
        $labelField = $this->modx->getOption('mpc_cmp_resource_label_field', null, 'pagetitle');

        $out = [];
        foreach ($rids as $rid) {
            $label = $rid;
            $res   = $this->modx->getObject('modResource', [$field => $rid]);
            if ($res) {
                $title = (string)$res->get($labelField);
                if ($title !== '') {
                    $label = $rid . ' — ' . $title;
                }
            }
            $out[] = ['rid' => $rid, 'label' => $label];
        }
        return $out;
    }

    // ---------------------------------------------------------------- apply

    private function doApply()
    {
        $token = \MpcServices\Handlers\Support\PathName::base((string)$this->getProperty('token', '')); // защита от traversal
        if ($token === '' || !preg_match('/^imp_[a-z0-9]+\.(xlsx|zip)$/i', $token)) {
            return $this->failure($this->modx->lexicon('mpc_err_no_file'));
        }
        $stored = $this->tmpDir() . $token;
        if (!is_file($stored)) {
            return $this->failure($this->modx->lexicon('mpc_err_import_expired'));
        }
        $this->stored = $stored;

        $selRaw = $this->getProperty('selections', '[]');
        $selections = is_array($selRaw) ? $selRaw : json_decode((string)$selRaw, true);
        $byId = [];
        foreach ((array)$selections as $sel) {
            $tid = (string)($sel['target'] ?? '');
            if ($tid !== '') {
                $byId[(int)($sel['id'] ?? -1)] = $tid;
            }
        }

        $sheets = $this->read($stored);

        // Снимок нужен и на применении: план считается заново по актуальному
        // состоянию файлов, а не берётся из превью — между превью и apply
        // менеджер мог править словарь в соседней вкладке браузера.
        $snapshotId = \MpcServices\Handlers\Lexicon\LexiconBatchService::snapshotIdFrom($sheets);
        $reject     = $this->service()->snapshots()->reject($snapshotId);
        if ($snapshotId === '' || $reject !== '') {
            return $this->failure(\MpcServices\Handlers\Lexicon\LexiconBatchService::snapshotErrorText($snapshotId === '' ? 'no-snapshot' : $reject));
        }

        $sheetsPlan = $this->service()->sheetPlan($sheets);
        unset($sheets);
        $desired    = $this->service()->desiredFromPlan($sheetsPlan, $byId);
        unset($sheetsPlan);
        if (empty($desired)) {
            \MpcServices\Handlers\Lexicon\WorkbookLimits::fail('no_rows');
        }

        $applied = $this->service()->importBook($desired, $snapshotId, $this->resolutions());
        if ($applied['error'] !== '') {
            return $this->failure(\MpcServices\Handlers\Lexicon\LexiconBatchService::snapshotErrorText($applied['error']));
        }
        $this->clearPending($applied['written']);

        $this->modx->cacheManager->refresh(['lexicon_topics' => []]);
        $summary = $applied['summary'];

        $unresolved = count($applied['conflicts']);
        $message = 'Записано значений: ' . $applied['applied']
            . ', очищено: ' . $applied['cleared']
            . ', без изменений: ' . ($summary[\MpcServices\Handlers\Lexicon\LexiconMerge::NOOP] ?? 0)
            . ($unresolved > 0 ? ', ждут решения: ' . $unresolved : '');

        return $this->success($message, [
            'applied'   => $applied['applied'],
            'cleared'   => $applied['cleared'],
            'stale'     => [], // сверка и запись идут под одной блокировкой
            'conflicts' => $this->conflictRows($applied['conflicts']),
            'failed'    => $applied['failed'],
            'backup'    => $applied['backup'],
            'summary'   => $summary,
        ]);
    }

    // ---------------------------------------------------------------- helpers

    /** Пакетный сервис словаря — один на весь запрос. */
    private function service(): \MpcServices\Handlers\Lexicon\LexiconBatchService
    {
        if ($this->service === null) {
            $this->service = \MpcServices\Handlers\Lexicon\LexiconBatchService::fromModx(
                $this->modx,
                function (string $v): string {
                    return $this->sanitizeValue($v);
                }
            );
        }
        return $this->service;
    }

    /** Конфликты и пропуски в виде строк для грида превью. */
    private function conflictRows(array $ops): array
    {
        $out = [];
        foreach ($ops as $op) {
            $out[] = [
                'address' => \MpcServices\Handlers\Lexicon\LexiconBatchService::address($op),
                'lang'    => (string)($op['lang'] ?? ''),
                'rid'     => (string)($op['rid'] ?? ''),
                'key'     => (string)($op['key'] ?? ''),
                'base'    => $op['base'] ?? null,
                'current' => array_key_exists('actual', $op) ? $op['actual'] : ($op['current'] ?? null),
                'desired' => $op['desired'] ?? null,
                'reason'  => (string)($op['reason'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Решения менеджера по конфликтам: адрес => ['decision'=>mine|server,
     * 'seen'=>значение, которое ему показали]. `seen` обязателен для проверки
     * на устаревание: файл могли переписать, пока конфликт был на экране.
     */
    private function resolutions(): array
    {
        $raw = $this->getProperty('resolutions', '[]');
        $data = is_array($raw) ? $raw : json_decode((string)$raw, true);
        if (!is_array($data)) {
            return [];
        }

        $out = [];
        foreach ($data as $address => $decision) {
            if (is_array($decision)) {
                $out[(string)$address] = [
                    'decision' => (string)($decision['decision'] ?? ''),
                    'seen'     => array_key_exists('seen', $decision) ? $decision['seen'] : null,
                ];
                continue;
            }
            $out[(string)$address] = (string)$decision;
        }
        return $out;
    }

    /** Снять с реестра непереведённых ключи, которым импорт дал перевод. */
    private function clearPending(array $written): void
    {
        unset($written[$this->defaultLang]);
        $pending = new \MpcServices\Handlers\PendingTranslations($this->lexiconBase);
        foreach ($written as $lang => $byRid) {
            foreach ($byRid as $rid => $keys) {
                $pending->removeAll((string)$lang, (string)$rid, $keys);
            }
        }
    }

    /** Существующие rid (basenames .inc.php дефолтного языка), кроме системных. */
    private function sanitizeValue(string $value): string
    {
        if ($this->allowedTags !== '') {
            $value = strip_tags($value, array_filter(array_map('trim', explode(',', $this->allowedTags))));
        } else {
            $value = strip_tags($value);
        }
        if (!$this->allowModxTags) {
            $value = preg_replace('/\[\[.+?\]\]/s', '', $value);
            $value = preg_replace('/\{.+?\}/s', '', $value);
        }
        return (string)$value;
    }

    private function tmpDir(): string
    {
        $dir = $this->modx->getCachePath() . 'mpc_import/';
        \MpcServices\Handlers\Support\Dir::make($dir);
        return $dir;
    }

    /** Удаляет временные файлы старше 15 минут. */
    private function gcTmp(string $dir): void
    {
        foreach (glob($dir . '*') ?: [] as $f) {
            if (is_file($f) && (time() - (int)@filemtime($f)) > 900) {
                @unlink($f);
            }
        }
    }
}
return 'MigxpageconfiguratorLexiconsImportProcessor';
