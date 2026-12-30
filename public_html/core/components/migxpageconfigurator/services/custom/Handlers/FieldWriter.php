<?php

namespace MpcServices\Handlers;

/**
 * Запись значения поля по адресу — публичный write-API mpc 2.4.0.
 * Используется mpcVisualEditor (и любым внешним вызовом) для сохранения правок.
 *
 * Адрес:
 *   [
 *     'type'        => 'rfield' | 'tv' | 'field',
 *     'resourceId'  => int,
 *     'fieldName'   => string,
 *     'level'       => 'local' | 'template' | 'global',   // только для type=field (M2)
 *     'section'     => string,                             // для type=field
 *     'idx'         => int,                                // для multi-row
 *     'parentField' => string,                             // для вложенных
 *   ]
 *
 * Реализовано (M4):
 *   - type=rfield — нативная колонка ресурса (из белого списка editableResourceFields);
 *   - type=tv     — значение TV ресурса.
 * НЕ реализовано: type=field (mpc_config) — требует иерархии уровней (M2) и
 * согласованной работы с lexicon-значениями. См. writeConfigField().
 */
class FieldWriter
{
    private \modX $modx;

    /** @var string[] белый список редактируемых нативных полей ресурса */
    private array $editableResourceFields;

    /** Имя TV с конфигом секций (mpc_config). */
    private string $configTvName;

    /** ID ресурса со статичными блоками (база для template/global уровней). */
    private int $staticBlocksPageId;

    /** Включены ли лексиконы (тогда поля хранят ключи, текст — в lexicon-файле). */
    private bool $useLexicons;

    /** Настройки для LexiconWriter (culture/пути/теги). */
    private array $lexProps;

    private ?LexiconWriter $lexWriterInstance = null;

    /** Props для LexiconManager (решение «лексиконизировать»: content-type + exclude). */
    private array $lmProps;

    private ?\MpcServices\Handlers\Grabber\LexiconManager $lmInstance = null;

    /** Кэш: имя поля mpc_base → inputTVtype (для content-type config-полей). */
    private ?array $baseInputTypes = null;

    private ?Support\SectionIsolation $isolationInstance = null;

    /** @var callable|null см. {@see Support\SectionIsolation} */
    private $cascade;

    public function __construct(\modX $modx, array $properties = [])
    {
        $this->modx = $modx;

        $list = $properties['editableResourceFields'] ?? $this->modx->getOption(
            'mpc_editable_resource_fields',
            null,
            'longtitle,description,introtext,content,menutitle'
        );
        $this->editableResourceFields = is_array($list)
            ? $list
            : array_values(array_filter(array_map('trim', explode(',', (string)$list))));

        $this->configTvName = (string)($properties['commonConfigTvName']
            ?? $this->modx->getOption('mpc_common_config_name', null, 'mpc_config'));
        $this->staticBlocksPageId = (int)($properties['staticBlocksPageId']
            ?? $this->modx->getOption('mpc_static_block_page_id', null, 1));

        $this->useLexicons = (bool)($properties['useLexicons']
            ?? $this->modx->getOption('mpc_use_lexicons', null, false));
        // Язык записи — по правилу «пишем туда, откуда читает витрина»:
        // cultureKey текущего контекста, а cookie mpc_lang учитывается, только
        // если mpc её реально применяет и значение разрешено в контексте.
        // См. {@see \MpcServices\Handlers\Support\Culture}.
        $culture = $properties['culture'] ?? Support\Culture::resolve($this->modx);
        $this->lexProps = [
            'culture'              => $culture,
            'corePath'             => (string)$this->modx->getOption('core_path', null, ''),
            'lexiconPath'          => (string)$this->modx->getOption('mpc_lexicon_path', null, 'components/migxpageconfigurator/lexicon/'),
            'lexiconFilenameField' => (string)$this->modx->getOption('mpc_lexicon_filename_field', null, 'id'),
            'allowedTags'          => explode(',', (string)$this->modx->getOption('mpc_allowed_tags', null, '')),
            'allowModxTags'        => (bool)$this->modx->getOption('mpc_allow_modx_tags', null, false),
        ];

        // Решение «лексиконизировать ли поле» берём КАНОНИЧНОЕ (как нарезка):
        // content-type ∈ mpc_translated_content + exclude_lexicons. Те же props,
        // что собирает Base::initialize для грабера/каттера.
        $translatable = (string)$this->modx->getOption('mpc_translated_content', '', 'text,image,poster,video,audio');
        $excludeFile = (string)$this->modx->getOption(
            'mpc_exclude_lexicons_filename',
            '',
            'components/migxpageconfigurator/services/exclude_lexicons.inc.php'
        );
        $excludeLexiconFields = \MpcServices\Handlers\Support\ExcludedLexicons::load(
            (string)$this->modx->getOption('core_path', null, ''),
            $excludeFile,
            function (string $text): void {
                $this->modx->log(\modX::LOG_LEVEL_ERROR, '[MPC] ' . $text);
            }
        );
        $this->cascade = $properties['cascade'] ?? null;
        $this->lmProps = array_merge($this->lexProps, [
            'useLexicons'              => $this->useLexicons,
            'translatableContentTypes' => array_map('trim', explode(',', $translatable)),
            'excludeLexiconFields'     => $excludeLexiconFields,
        ]);
    }

    /** LexiconManager для решения «лексиконизировать» (ленивый; useLexicons — текущий). */
    private function lexiconManager(): \MpcServices\Handlers\Grabber\LexiconManager
    {
        if ($this->lmInstance === null) {
            $props = $this->lmProps;
            $props['useLexicons'] = $this->useLexicons;
            $this->lmInstance = new \MpcServices\Handlers\Grabber\LexiconManager($this->modx, $props);
        }
        return $this->lmInstance;
    }

    private ?\MpcServices\Handlers\LexiconSync $lexSyncInstance = null;

    /** Общий сервис синхронизации языков + pending (ленивый). */
    private function lexiconSync(): \MpcServices\Handlers\LexiconSync
    {
        if ($this->lexSyncInstance === null) {
            $base    = $this->lexProps['corePath'] . $this->lexProps['lexiconPath'];
            $default = $this->defaultLanguage();
            $langs   = explode(',', (string)Support\Culture::contextSetting($this->modx, 'mpc_available_languages', ''));
            $this->lexSyncInstance = new \MpcServices\Handlers\LexiconSync($base, $default, $langs, new \MpcServices\Helpers\Logging($this->modx));
        }
        return $this->lexSyncInstance;
    }

    /**
     * Культура языка по умолчанию (источник оригиналов для лексиконов).
     * С контекстным переопределением: на мультиконтекстном сайте у каждого
     * поддомена свой mpc_default_language, и сравнение culture===default должно
     * идти по языку ТЕКУЩЕГО контекста, а не по глобальной настройке.
     */
    private function defaultLanguage(): string
    {
        return Support\Culture::defaultLanguage($this->modx);
    }

    /**
     * Каноничное решение «лексиконизировать ли поле» — ТО ЖЕ, что нарезка
     * (`LexiconManager::shouldLexiconize`): content-type ∈ mpc_translated_content
     * + exclude_lexicons (по имени / полному пути / префиксному ключу). Заменяет
     * прежнюю эвристику «есть ли ключ у соседей».
     *
     * @param string $contentType text|image|… (по виду поля, как у грабера)
     * @param array  $path        путь строк [{field,idx},…] — для idx-less цепочки
     *                            parentFieldName (как каттер, на уровне схемы)
     * @param string $prefix      lexicon_prefix секции (config-поля) или '' (rfield/tv)
     */
    private function shouldLexiconizeField(string $contentType, string $fieldName, array $path, string $prefix, bool $isStatic): bool
    {
        $parent = '';
        foreach ($path as $seg) {
            $parent = \MpcServices\Handlers\Grabber\LexiconManager::appendLexiconParent($parent, (string)$seg['field'], 0);
        }
        $lm = $this->lexiconManager();
        $lm->setContext($prefix, $isStatic);
        return $lm->shouldLexiconize($contentType, $fieldName, $parent);
    }

    /** Content-type поля по виду: config → inputTVtype из mpc_base; tv → modTemplateVar.type; image→image, иначе text. */
    private function mapInputToContentType(string $inputType): string
    {
        return stripos($inputType, 'image') !== false ? 'image' : 'text';
    }

    private function configFieldContentType(string $fieldName): string
    {
        return $this->mapInputToContentType($this->baseInputType($fieldName));
    }

    private function tvContentType(string $tvName): string
    {
        // По ТИПУ TV через единый маппер (как грабёж data-mpc-tv): нетранслируемые
        // типы (number/date/email/url/file/listbox/…) → 'raw' → не лексиконятся.
        // Тип неизвестен (TV нет в БД) → дефолт 'text': запись в лексикон
        // дополнительно гейтится наличием ключа (LexiconWriter::has в writeTv),
        // поэтому нелексиконизированные TV всё равно уходят в колонку. Без дефолта
        // contentTypeForTvType('') = 'raw' блокировал бы правку перевода текстовых TV.
        $tv   = $this->modx->getObject('modTemplateVar', ['name' => $tvName]);
        $type = $tv ? (string)$tv->get('type') : '';
        return $type !== ''
            ? \MpcServices\Handlers\Grabber\ContentTypeHelper::contentTypeForTvType($type)
            : 'text';
    }

    /** inputTVtype поля из formtabs mpc_base (кэш по всем табам). '' если не найдено. */
    private function baseInputType(string $fieldName): string
    {
        if ($this->baseInputTypes === null) {
            $this->baseInputTypes = [];
            $base = (string)$this->modx->getOption('mpc_base_section_name', null, 'mpc_base');
            if ($cfg = $this->modx->getObject('migxConfig', ['name' => $base])) {
                $tabs = json_decode((string)$cfg->get('formtabs'), true);
                if (is_array($tabs)) {
                    foreach ($tabs as $tab) {
                        foreach ($tab['fields'] ?? [] as $f) {
                            $name = (string)($f['field'] ?? '');
                            if ($name !== '' && !isset($this->baseInputTypes[$name])) {
                                $this->baseInputTypes[$name] = (string)($f['inputTVtype'] ?? '');
                            }
                        }
                    }
                }
            }
        }
        return $this->baseInputTypes[$fieldName] ?? '';
    }

    /**
     * @param array $address см. docblock класса
     * @param mixed $value
     * @return array ['success'=>bool, 'message'=>string, 'data'=>array]
     */
    public function write(array $address, $value): array
    {
        $type       = (string)($address['type'] ?? 'field');

        // Произвольный лексиконный ключ (data-mpc-lexicon) — без привязки к
        // ресурсу/секции/полю, поэтому ДО гварда resourceId/fieldName.
        if ($type === 'lexicon') {
            return $this->writeArbitraryLexicon($address, $value);
        }

        $resourceId = (int)($address['resourceId'] ?? 0);
        $fieldName  = (string)($address['fieldName'] ?? '');

        if ($resourceId <= 0 || $fieldName === '') {
            return $this->result(false, 'invalid address: resourceId and fieldName required');
        }

        switch ($type) {
            case 'rfield':
                return $this->writeResourceField($resourceId, $fieldName, $value);
            case 'tv':
                return $this->writeTv($resourceId, $fieldName, $value);
            case 'field':
                return $this->writeConfigField($address, $value);
            default:
                return $this->result(false, 'unknown address type: ' . $type);
        }
    }

    /**
     * Правка произвольного лексиконного ключа (data-mpc-lexicon) из редактора.
     * Адрес: ['type'=>'lexicon','topic'=>?string,'key'=>string]. Топик берём из
     * маркера; если пуст — резолвер сканирует mpc_arbitrary_lexicon_topics. Поиск:
     * текущий язык → дефолт (создаём в текущем) → «Ключ не найден». Пишем в файл
     * ТЕКУЩЕГО языка (LexiconWriter::set — read-modify-write + санитайз).
     */
    private function writeArbitraryLexicon(array $address, $value): array
    {
        if (!$this->useLexicons) {
            return $this->result(false, 'лексиконы выключены (mpc_use_lexicons)');
        }
        $key   = trim((string)($address['key'] ?? ''));
        $topic = trim((string)($address['topic'] ?? ''));
        if (!ArbitraryLexicon::validKey($key)) {
            return $this->result(false, 'некорректный ключ лексикона');
        }
        if (!is_scalar($value)) {
            return $this->result(false, 'значение лексикона должно быть скалярным');
        }

        $topics = array_values(array_filter(array_map(
            'trim',
            explode(',', (string)$this->modx->getOption('mpc_arbitrary_lexicon_topics', null, ''))
        )));
        $resolver = new ArbitraryLexiconResolver(
            $this->lexProps['corePath'] . $this->lexProps['lexiconPath'],
            $this->defaultLanguage(),
            $topics
        );
        $resolved = $resolver->resolve($topic, $key, $this->lexProps['culture']);
        if ($resolved === null) {
            return $this->result(false, 'Ключ не найден');
        }

        if (!$this->lexiconWriter()->set($resolved['topic'], $key, (string)$value)) {
            return $this->result(false, 'не удалось записать лексикон');
        }
        return $this->result(true, 'saved', [
            'type'  => 'lexicon',
            'topic' => $resolved['topic'],
            'key'   => $key,
        ]);
    }

    private function writeResourceField(int $rid, string $field, $value): array
    {
        if (!in_array($field, $this->editableResourceFields, true)) {
            return $this->result(false, 'resource field is not editable: ' . $field);
        }
        /** @var \modResource|null $resource */
        $resource = $this->modx->getObject('modResource', $rid);
        if (!$resource) {
            return $this->result(false, 'resource not found: ' . $rid);
        }

        // Лексиконный режим (единое решение: useLexicons + content-type 'text' +
        // exclude_lexicons): значение уезжает в словарь под ключом
        // mpc_resource_<field>, а в КОЛОНКУ ресурса пишется сам этот ключ. Рендер
        // резолвит ключ через `| lexicon` (per-resource перевод). Без лексиконов —
        // значение пишется в колонку как есть.
        if ($this->useLexicons && $this->shouldLexiconizeField('text', $field, [], '', false)) {
            $writer = $this->lexiconWriter();
            $ident  = $writer->identifier($rid);
            $key    = 'mpc_resource_' . $field;
            $oldOriginal = (string)$resource->get($field); // значение колонки ДО перезаписи ключом
            if (!$writer->set($ident, $key, is_scalar($value) ? (string)$value : '')) {
                return $this->result(false, 'failed to write lexicon entry');
            }
            // ПЕРВАЯ лексиконизация в НЕ дефолтном языке: старый литерал колонки —
            // это оригинал дефолтного языка. Сохраняем его в словарь дефолтного
            // языка, иначе он потеряется (колонка перезапишется ключом, а syncKey
            // зальёт дефолт плейсхолдером текущего языка).
            if ($oldOriginal !== '' && $oldOriginal !== $key
                && $this->lexProps['culture'] !== $this->defaultLanguage()) {
                $this->lexiconSync()->seedDefaultOriginal((string)$ident, $key, $oldOriginal);
            }
            $resource->set($field, $key); // в колонку — ключ словаря
            if (!$resource->save()) {
                return $this->result(false, 'failed to save resource ' . $rid);
            }
            // Синхронизация: перевод снимаем с pending; новый оригинал (дефолтный
            // язык) распространяем плейсхолдером по другим языкам + pending.
            $this->lexiconSync()->syncKey((string)$ident, $key, is_scalar($value) ? (string)$value : '', $this->lexProps['culture']);
            $this->afterSave($resource, ['type' => 'rfield', 'fieldName' => $field, 'lexicon' => true]);
            return $this->result(true, 'saved', ['type' => 'rfield', 'resourceId' => $rid, 'fieldName' => $field, 'lexicon' => true]);
        }

        if (!is_scalar($value)) {
            return $this->result(false, 'значение поля ресурса должно быть скалярным: ' . $field);
        }
        $resource->set($field, $value);
        if (!$resource->save()) {
            return $this->result(false, 'failed to save resource ' . $rid);
        }
        $this->afterSave($resource, ['type' => 'rfield', 'fieldName' => $field]);
        return $this->result(true, 'saved', ['type' => 'rfield', 'resourceId' => $rid, 'fieldName' => $field]);
    }

    private function writeTv(int $rid, string $tv, $value): array
    {
        /** @var \modResource|null $resource */
        $resource = $this->modx->getObject('modResource', $rid);
        if (!$resource) {
            return $this->result(false, 'resource not found: ' . $rid);
        }
        if (!method_exists($resource, 'setTVValue')) {
            return $this->result(false, 'setTVValue unavailable on resource');
        }

        // Простой image-TV (modTemplateVar.type === 'image') хранит ПУТЬ-строку, а
        // редактор картинки присылает migx-запись (массив src/alt/title/width/height).
        // Если записать запись как есть, каттер выведет её JSON сырьём в
        // src="{$resource.tvs.<name>}", а фигурная скобка свалит Fenom при запекании
        // parsed/ ("Unexpected token ':' near '{\"MIGX_id\":'"). Сводим к URL.
        // migximage/image+ (хранят JSON по дизайну) сюда не попадают — только точный 'image'.
        if (RecordUtil::isRecordValue($value)) {
            $tvObj = $this->modx->getObject('modTemplateVar', ['name' => $tv]);
            if ($tvObj && (string)$tvObj->get('type') === 'image') {
                $rec   = RecordUtil::decodeRecord($value);
                $first = reset($rec);
                $value = is_array($first) ? (string)($first['src'] ?? $first['url'] ?? '') : (string)$first;
            }
        }

        // Лексиконный режим (зеркало writeResourceField): значение TV уезжает в
        // словарь под ключом mpc_resource_tv_<name>, а в значение TV пишется сам
        // этот ключ. Рендер резолвит его через `| lexicon`. Решение «лексиконизи-
        // ровать» — ЕДИНОЕ (useLexicons + content-type TV + exclude), content-type
        // берётся из БД (modTemplateVar.type). Без лексиконов — значение в TV как есть.
        if ($this->useLexicons && $this->shouldLexiconizeField($this->tvContentType($tv), $tv, [], '', false)) {
            $writer = $this->lexiconWriter();
            $ident  = $writer->identifier($rid);
            $key    = 'mpc_resource_tv_' . $tv;
            $oldOriginal = (string)$resource->getTVValue($tv); // значение TV ДО перезаписи ключом
            if (!$writer->set($ident, $key, is_scalar($value) ? (string)$value : '')) {
                return $this->result(false, 'failed to write lexicon entry');
            }
            // ПЕРВАЯ лексиконизация в НЕ дефолтном языке: старый литерал TV — оригинал
            // дефолтного языка, сохраняем его в словарь дефолтного языка (см. rfield).
            if ($oldOriginal !== '' && $oldOriginal !== $key
                && $this->lexProps['culture'] !== $this->defaultLanguage()) {
                $this->lexiconSync()->seedDefaultOriginal((string)$ident, $key, $oldOriginal);
            }
            $resource->setTVValue($tv, $key); // в значение TV — ключ словаря
            $this->lexiconSync()->syncKey((string)$ident, $key, is_scalar($value) ? (string)$value : '', $this->lexProps['culture']);
            $this->afterSave($resource, ['type' => 'tv', 'fieldName' => $tv, 'lexicon' => true]);
            return $this->result(true, 'saved', ['type' => 'tv', 'resourceId' => $rid, 'fieldName' => $tv, 'lexicon' => true]);
        }

        $resource->setTVValue($tv, $value);
        $this->afterSave($resource, ['type' => 'tv', 'fieldName' => $tv]);
        return $this->result(true, 'saved', ['type' => 'tv', 'resourceId' => $rid, 'fieldName' => $tv]);
    }

    /**
     * Запись значения config-поля (mpc_config) с учётом уровня.
     *
     * Уровни (приоритет рендера resource > type > global):
     *   resource (alias local)    — TV mpc_config самого ресурса (resourceId);
     *   type     (alias template) — донор: ребёнок staticBlocksPage с тем же шаблоном;
     *   global                    — staticBlocksPage (mpc_static_block_page_id).
     *
     * Лексиконы: в лексиконном режиме поле mpc_config хранит КЛЮЧ, а текст — в
     * lexicon-файле. Поэтому если текущее значение поля (или под-поля медиа-
     * записи) — ключ лексикона, пишем НОВОЕ значение в лексикон, а ключ в
     * конфиге сохраняем (см. applyLexicon/mergeRecordWithLexicon). Не-лексиконные
     * значения пишутся прямо в конфиг. Деградирует само: лексиконы выключены /
     * поле не лексиконилось → ключей нет → всё литералом.
     *
     * ВНИМАНИЕ (инвалидация, проверить): правка на template/global уровне
     * влияет на все ресурсы шаблона/сайта — нужна более широкая инвалидация
     * кэша, чем resource-cache одного контекста.
     */
    /**
     * Резолвит целевой ресурс/уровень/configJson для записи config-поля с учётом
     * наследования (секции нет в ресурсе → выбор пользователя $address['inherit']):
     *   'type' — пишем в конфиг ТИПА; 'copy' — сидируем секцию в РЕСУРС;
     *   ''     — code=inherit_choice (фронт спросит). global/type приходят разрешёнными.
     * Возврат: ['resource','level','configJson'] или ['error'=>result()] для раннего выхода.
     * Признак $address['isolate'] добавляет 'copy' — секцию, которую ещё предстоит сохранить.
     */
    private function resolveConfigWriteTarget(array $address): array
    {
        $level   = (string)($address['level'] ?? 'resource');
        $inherit = (string)($address['inherit'] ?? '');
        $rid     = (int)($address['resourceId'] ?? 0);
        $section = (string)($address['section'] ?? '');

        if (!empty($address['isolate'])) {
            // Внешняя запись: страницы, с которых секция наследуется, не меняются.
            $copy = $this->isolation()->prepare($rid, $section);
            return ['resource' => $copy->resource, 'level' => 'resource', 'configJson' => $copy->json, 'copy' => $copy];
        }

        if ($level === 'resource') {
            $resource = $this->resolveLevelResource('resource', $rid);
            if (!$resource) {
                return ['error' => $this->result(false, 'target resource for level "resource" not found')];
            }
            $configJson = (string)$resource->getTVValue($this->configTvName);
            if (!$this->configHasSection($configJson, $section)) {
                if ($inherit === 'type') {
                    $level = 'type';
                    $resource = $this->resolveLevelResource('type', $rid);
                    if (!$resource) {
                        return ['error' => $this->result(false, 'type resource not found for level "type"')];
                    }
                    $configJson = (string)$resource->getTVValue($this->configTvName);
                } elseif ($inherit === 'copy') {
                    $seed = $this->seedSectionIntoResource($resource, $rid, $section);
                    if (empty($seed['success'])) {
                        return ['error' => $seed];
                    }
                    $configJson = (string)($seed['data']['json'] ?? '');
                } else {
                    // Нет выбора → фронт спросит: скопировать секцию в ресурс ИЛИ
                    // открыть страницу-источник (тип). Отдаём id+URL type-ресурса.
                    $data = ['code' => 'inherit_choice', 'section' => $section];
                    $typeRes = $this->resolveLevelResource('type', $rid);
                    if ($typeRes) {
                        $data['typeResourceId'] = (int)$typeRes->get('id');
                        $data['typeUrl'] = $this->modx->makeUrl((int)$typeRes->get('id'), '', '', 'full');
                    }
                    return ['error' => $this->result(false, 'section inherited from type', $data)];
                }
            }
        } else {
            $resource = $this->resolveLevelResource($level, $rid);
            if (!$resource) {
                return ['error' => $this->result(false, 'target resource for level "' . $level . '" not found')];
            }
            $configJson = (string)$resource->getTVValue($this->configTvName);
        }

        return ['resource' => $resource, 'level' => $level, 'configJson' => $configJson];
    }

    /**
     * Лексикон-aware трансформация значения config-поля перед записью:
     *  - медиа/img-запись → мерж/генерация лексикон-ключей под-полей;
     *  - значение существующего ключа → пишем в лексикон (ранний возврат result);
     *  - новое лексиконизируемое поле → генерим ключ, в конфиг кладём ключ.
     * raw=1 / useLexicons=0 → значение без изменений.
     * Возврат: ['result'=>result()] (ранний выход) или ['value'=>$value].
     */
    private function applyLexiconToConfigValue(ConfigFieldWriter $cfw, $resource, string $level, string $configJson, array $address, $value): array
    {
        if (!$this->useLexicons || !empty($address['raw'])) {
            return ['value' => $value];
        }
        $writer  = $this->lexiconWriter();
        $ident   = $writer->identifier((int)$resource->get('id'));
        $current = $cfw->getValue($configJson, $address)['data']['value'] ?? null;

        // Запись процессором: ключа ещё нет — решает вывод в шаблоне, см. PageText.
        if (!empty($address['isolate'])
            && (!is_string($current) || !$writer->has($ident, $current) || $this->lexiconManager()->isExcluded($current)
                || Support\PageText::sharesKey($configJson, (string)$address['section'], $current))) {
            $text = new Support\PageText($this->modx, $this->lexiconManager(), $writer, $ident);
            return ['value' => $text->store($configJson, $address, $this->addressPath($address), $current, $value)];
        }

        // Предикат exclude обязателен: медиа-ветка сама решает, заводить ли ключ,
        // и без него `mpc_exclude_lexicons_filename` на картинки не действует
        // (до 2.5.59-rc exclude читался только в shouldLexiconizeField ниже).
        $merger = new MediaLexiconMerger(
            $writer,
            $ident,
            fn(string $key): bool => $this->lexiconManager()->isExcluded($key)
        );
        if (RecordUtil::isRecordValue($value)) {
            $prefix = $this->sectionPrefix($configJson, (string)($address['section'] ?? ''));
            if ($merger->isMediaWithSources($value)) {
                // picture/video/audio: вложенный img + sources → глубокий мерж лексикона.
                $value = $merger->mergeMediaRecord($current, $value, $prefix, (string)($address['fieldName'] ?? ''));
            } elseif ($merger->recordHasLexiconKeys($current)) {
                // плоская img-запись с ключами → мерж по под-полям.
                $value = $merger->mergeRecordWithLexicon($current, $value);
            } else {
                // новая плоская img-запись → генерим ключи src/alt/title.
                $value = $merger->newRecordWithLexiconKeys($address, $value, $prefix);
            }
        } elseif (is_string($current) && $current !== '' && !RecordUtil::isRecordValue($current)
            && $writer->has($ident, $current)
            // Ключ, попавший под exclude, больше не принимает значения: иначе
            // запись, заведённая до появления паттерна, жила бы вечно. Значение
            // уходит дальше по веткам и ложится в конфиг литералом.
            && !$this->lexiconManager()->isExcluded($current)) {
            if (!$writer->set($ident, $current, is_scalar($value) ? (string)$value : '')) {
                return ['result' => $this->result(false, 'failed to write lexicon entry')];
            }
            $this->afterSave($resource, [
                'type' => 'field', 'level' => $level, 'lexicon' => true,
                'section' => (string)($address['section'] ?? ''),
                'fieldName' => (string)($address['fieldName'] ?? ''),
            ]);
            return ['result' => $this->result(true, 'saved', ['type' => 'field', 'level' => $level, 'lexicon' => true])];
        } elseif (is_string($value) && $value !== '' && !RecordUtil::isRecordValue($value)
            && ($current === null || $current === '' || (is_string($current) && !$writer->has($ident, $current)))
            && $this->shouldLexiconizeField(
                $this->configFieldContentType((string)($address['fieldName'] ?? '')),
                (string)($address['fieldName'] ?? ''),
                $this->addressPath($address),
                $this->sectionPrefix($configJson, (string)($address['section'] ?? '')),
                (string)($address['level'] ?? '') === 'global'
            )) {
            // НОВОЕ лексиконизируемое поле: ключа ещё нет. Генерим ключ как грабер,
            // пишем значение в лексикон, в конфиг кладём КЛЮЧ (иначе {$field|lexicon}
            // вернёт '' для литерала). Только если поле реально лексиконится.
            $key = $this->makeLexiconKey($configJson, $address);
            if ($key !== '' && $writer->set($ident, $key, (string)$value)) {
                $value = $key;
            }
        }

        return ['value' => $value];
    }

    private function writeConfigField(array $address, $value): array
    {
        $target = $this->resolveConfigWriteTarget($address);
        if (isset($target['error'])) {
            return $target['error'];
        }
        $resource   = $target['resource'];
        $level      = $target['level'];
        $configJson = $target['configJson'];

        if ($configJson === '') {
            return $this->result(false, 'empty mpc_config for level "' . $level . '"');
        }

        $cfw = new ConfigFieldWriter();

        if (isset($target['copy'])) {
            // Копию сохраняем, только когда правка заведомо пройдёт: отказ не оставляет следов.
            $try = $cfw->setValue($configJson, $address, $value);
            if (!$try['success']) {
                return $try;
            }
            $this->isolation()->save($target['copy'], (int)$resource->get('id'));
        }

        $applied = $this->applyLexiconToConfigValue($cfw, $resource, $level, $configJson, $address, $value);
        if (isset($applied['result'])) {
            return $applied['result'];
        }
        $value = $applied['value'];

        $res = $cfw->setValue($configJson, $address, $value);
        if (!$res['success']) {
            return $res;
        }
        if (!method_exists($resource, 'setTVValue')) {
            return $this->result(false, 'setTVValue unavailable on resource');
        }
        $this->storeConfig($resource, $address, $res['data']['json']);

        $this->afterSave($resource, [
            'type'      => 'field',
            'level'     => $level,
            'section'   => (string)($address['section'] ?? ''),
            'fieldName' => (string)($address['fieldName'] ?? ''),
        ]);

        return $this->result(true, 'saved', ['type' => 'field', 'level' => $level]);
    }

    /**
     * Ключ лексикона для НОВОГО поля. ФОРМАТ — через ЕДИНУЮ функцию
     * {@see \MpcServices\Handlers\Grabber\LexiconManager::getLexiconKey} (та же,
     * что у грабера), чтобы ключи редактора и грабера не разъезжались (напр. idx=0
     * → без суффикса). prefix — из lexicon_prefix секции. '' если префикса нет.
     * Вложенность любой глубины — через getLexiconKeyForPath (единая схема).
     */
    private function makeLexiconKey(string $configJson, array $address): string
    {
        $field  = (string)($address['fieldName'] ?? '');
        $prefix = $this->sectionPrefix($configJson, (string)($address['section'] ?? ''));
        if ($field === '' || $prefix === '') {
            return '';
        }

        // Вложенность любой глубины — ключ собирает ЕДИНАЯ функция (та же схема
        // parentFieldName, что у грабера): top-level, строка списка (любой idx),
        // вложенная строка. Раньше тут был бейл на path>1 (→ литерал → пусто).
        return \MpcServices\Handlers\Grabber\LexiconManager::getLexiconKeyForPath(
            $prefix, $this->addressPath($address), $field
        );
    }

    /** lexicon_prefix секции из конфига ('' если нет). */
    private function sectionPrefix(string $configJson, string $section): string
    {
        $config = json_decode($configJson, true);
        if (!is_array($config)) {
            return '';
        }
        foreach ($config as $s) {
            if (is_array($s) && (($s['section_name'] ?? null) === $section || ($s['MIGX_formname'] ?? null) === $section)) {
                return (string)($s['lexicon_prefix'] ?? '');
            }
        }
        return '';
    }

    /** Есть ли секция в конфиге (по section_name/MIGX_formname). Пустой конфиг → нет. */
    private function configHasSection(string $configJson, string $section): bool
    {
        if ($configJson === '' || $section === '') {
            return false;
        }
        $config = json_decode($configJson, true);
        if (!is_array($config)) {
            return false;
        }
        foreach ($config as $s) {
            if (is_array($s) && (($s['section_name'] ?? null) === $section || ($s['MIGX_formname'] ?? null) === $section)) {
                return true;
            }
        }
        return false;
    }

    /**
     * «Скопировать секцию» (per-resource override наследуемой секции): берём
     * объект секции из конфига ТИПА, вписываем тем же ключом в mpc_config РЕСУРСА
     * и копируем лексикон-ключи секции (по lexicon_prefix) из файла типа в файл
     * ресурса. После этого правка идёт обычным resource-путём, а при рендере
     * мердж global→type→resource отдаёт ресурсные значения (чанк не трогаем —
     * ключ тот же, ресурсный лексикон перекрывает типовой). setTVValue здесь же,
     * т.к. лексиконная ветка writeConfigField может вернуться до записи конфига.
     *
     * @return array result(); при успехе data.json — новый конфиг ресурса.
     */
    private function seedSectionIntoResource($resource, int $rid, string $section): array
    {
        $typeRes = $this->resolveLevelResource('type', $rid);
        if (!$typeRes) {
            return $this->result(false, 'type resource not found for copy');
        }
        $typeConfig = json_decode((string)$typeRes->getTVValue($this->configTvName), true);
        if (!is_array($typeConfig)) {
            return $this->result(false, 'empty type config for copy');
        }

        $sectionKey = null;
        $sectionObj = null;
        foreach ($typeConfig as $k => $s) {
            if (is_array($s) && (($s['section_name'] ?? null) === $section || ($s['MIGX_formname'] ?? null) === $section)) {
                $sectionKey = $k;
                $sectionObj = $s;
                break;
            }
        }
        if ($sectionObj === null) {
            return $this->result(false, 'section "' . $section . '" not found in type config');
        }

        $resourceJson = (string)$resource->getTVValue($this->configTvName);
        $resourceConfig = $resourceJson !== '' ? json_decode($resourceJson, true) : [];
        if (!is_array($resourceConfig)) {
            $resourceConfig = [];
        }
        $resourceConfig[$sectionKey] = $sectionObj;
        $newJson = json_encode($resourceConfig, JSON_UNESCAPED_UNICODE);
        if (!method_exists($resource, 'setTVValue')) {
            return $this->result(false, 'setTVValue unavailable on resource');
        }
        $resource->setTVValue($this->configTvName, $newJson);

        // Лексикон-ключи секции: тот же ключ в файле ресурса перекроет типовой.
        if ($this->useLexicons) {
            $writer    = $this->lexiconWriter();
            $typeIdent = $writer->identifier((int)$typeRes->get('id'));
            $resIdent  = $writer->identifier($rid);
            $prefix    = (string)($sectionObj['lexicon_prefix'] ?? '');
            if ($prefix !== '' && $typeIdent !== '' && $resIdent !== '' && $typeIdent !== $resIdent) {
                foreach ($writer->all($typeIdent) as $key => $val) {
                    if (strpos((string)$key, $prefix) === 0) {
                        $writer->set($resIdent, (string)$key, (string)$val);
                    }
                }
            }
        }

        return $this->result(true, 'seeded', ['json' => $newJson]);
    }

    /**
     * Публичная обёртка: скопировать ОДНУ секцию из типа в ресурс (кнопка-замок в
     * сайдбаре редактора — выборочное копирование наследуемой секции по имени).
     */
    public function copyTypeSectionToResource(int $rid, string $section): array
    {
        $resource = $this->resolveLevelResource('resource', $rid);
        if (!$resource) {
            return $this->result(false, 'resource not found: ' . $rid);
        }
        return $this->seedSectionIntoResource($resource, $rid, $section);
    }

    /**
     * Копирование секций из ресурса-ТИПА в ресурс (кнопка «Скопировать секции из
     * типа» в гриде mpc_config). Два режима:
     *   - 'merge'     — добавить секции типа, которых ещё нет у ресурса (по ключу
     *                   MIGX_formname+lexicon_prefix); существующие правки целы;
     *   - 'overwrite' — заменить конфиг ресурса конфигом типа целиком.
     * В обоих режимах копируются лексикон-ключи добавленных секций (по prefix) из
     * файла типа в файл ресурса. Секции добавляются с НОВЫМИ ключами (append) —
     * не по индексу типа, чтобы не затирать чужие секции ресурса.
     *
     * @return array result(); data.json — новый конфиг ресурса, data.sections —
     *               сколько секций добавлено/скопировано.
     */
    public function copySectionsFromType(\modResource $resource, string $mode = 'merge'): array
    {
        $rid = (int)$resource->get('id');
        $typeRes = $this->resolveLevelResource('type', $rid);
        if (!$typeRes) {
            return $this->result(false, 'Ресурс-тип не найден для шаблона');
        }
        $typeConfig = json_decode((string)$typeRes->getTVValue($this->configTvName), true);
        if (!is_array($typeConfig) || !$typeConfig) {
            return $this->result(false, 'У типа нет секций для копирования');
        }

        $keyOf = static function ($s): string {
            return (string)($s['MIGX_formname'] ?? '') . '|'
                . (string)($s['lexicon_prefix'] ?? ($s['section_name'] ?? ''));
        };

        $resourceConfig = json_decode((string)$resource->getTVValue($this->configTvName), true);
        if (!is_array($resourceConfig)) {
            $resourceConfig = [];
        }

        if ($mode === 'overwrite') {
            $newConfig = array_values($typeConfig);
            $copiedSections = $newConfig;
        } else {
            $existing = [];
            foreach ($resourceConfig as $s) {
                if (is_array($s)) {
                    $existing[$keyOf($s)] = true;
                }
            }
            $newConfig = array_values($resourceConfig);
            $copiedSections = [];
            foreach ($typeConfig as $s) {
                if (!is_array($s) || isset($existing[$keyOf($s)])) {
                    continue;
                }
                $newConfig[] = $s;          // append с новым ключом
                $copiedSections[] = $s;
            }
        }

        $newJson = json_encode(array_values($newConfig), JSON_UNESCAPED_UNICODE);
        $resource->setTVValue($this->configTvName, $newJson);

        // Лексикон-ключи скопированных секций (по lexicon_prefix) тип → ресурс.
        if ($this->useLexicons && $copiedSections) {
            $writer    = $this->lexiconWriter();
            $typeIdent = $writer->identifier((int)$typeRes->get('id'));
            $resIdent  = $writer->identifier($rid);
            if ($typeIdent !== '' && $resIdent !== '' && $typeIdent !== $resIdent) {
                $typeLex = $writer->all($typeIdent);
                foreach ($copiedSections as $s) {
                    $prefix = (string)($s['lexicon_prefix'] ?? '');
                    if ($prefix === '') {
                        continue;
                    }
                    foreach ($typeLex as $key => $val) {
                        if (strpos((string)$key, $prefix) === 0) {
                            $writer->set($resIdent, (string)$key, (string)$val);
                        }
                    }
                }
            }
        }

        return $this->result(true, 'ok', ['json' => $newJson, 'sections' => count($copiedSections)]);
    }

    /** Нормализует адрес в путь [{field,idx},…] (из path либо parentField+idx). */
    private function addressPath(array $address): array
    {
        if (!empty($address['path']) && is_array($address['path'])) {
            $path = [];
            foreach ($address['path'] as $seg) {
                if (is_array($seg) && isset($seg['field'], $seg['idx']) && $seg['field'] !== '') {
                    $path[] = ['field' => (string)$seg['field'], 'idx' => (int)$seg['idx']];
                }
            }
            return $path;
        }
        $pf  = (string)($address['parentField'] ?? '');
        $idx = $address['idx'] ?? null;
        if ($pf !== '' && $idx !== null && $idx !== '') {
            return [['field' => $pf, 'idx' => (int)$idx]];
        }
        return [];
    }

    /**
     * Структурная операция над строками поля-списка: add | delete | move.
     * Адрес: level, resourceId, section, parentField (имя списка), op, + idx
     * (delete) / fromIdx,toIdx (move). Лексиконы не трогаем — значения строк
     * (вкл. лексикон-ключи) едут вместе со строкой при перестановке/удалении.
     */
    public function writeRowOp(array $address): array
    {
        $op = (string)($address['op'] ?? '');
        // inherit-aware резолв (как writeConfigField): если секция наследуется от
        // типа (в ресурсе её нет — конфиг пуст), вернёт code=inherit_choice. Фронт
        // покажет понятный диалог «скопировать секцию сюда» вместо «section not
        // found». inherit='copy' сидирует секцию в ресурс → дальше add/delete/move
        // идут обычным resource-путём.
        $target = $this->resolveConfigWriteTarget($address);
        if (isset($target['error'])) {
            return $target['error'];
        }
        $resource   = $target['resource'];
        $level      = $target['level'];
        $configJson = $target['configJson'];
        if ($configJson === '') {
            return $this->result(false, 'empty mpc_config for level "' . $level . '"');
        }

        $cfw = new ConfigFieldWriter();

        // Снимок поля-списка ДО операции — для отката из истории (revert
        // восстанавливает всё поле целиком, единообразно для add/delete/move).
        // Только top-level список (без path): вложенные не откатываем (revertable=0).
        $oldRows = null;
        if (empty($address['path'])) {
            $got = $cfw->getValue($configJson, [
                'section'   => (string)($address['section'] ?? ''),
                'fieldName' => (string)($address['parentField'] ?? ''),
            ]);
            if (!empty($got['success'])) {
                $oldRows = $got['data']['value'] ?? null;
            }
        }

        switch ($op) {
            case 'add':    $res = $cfw->addRow($configJson, $address); break;
            case 'delete': $res = $cfw->deleteRow($configJson, $address); break;
            case 'move':   $res = $cfw->moveRow($configJson, $address); break;
            default:       return $this->result(false, 'unknown row op: ' . $op);
        }
        if (!$res['success']) {
            return $res;
        }
        if (isset($target['copy'])) {
            $this->isolation()->save($target['copy'], (int)$resource->get('id'));
        }
        if (!method_exists($resource, 'setTVValue')) {
            return $this->result(false, 'setTVValue unavailable on resource');
        }
        $this->storeConfig($resource, $address, $res['data']['json']);

        $this->afterSave($resource, [
            'type'        => 'row',
            'op'          => $op,
            'level'       => $level,
            'section'     => (string)($address['section'] ?? ''),
            'fieldName'   => (string)($address['parentField'] ?? ''),
        ]);

        return $this->result(true, 'saved', [
            'type'    => 'row',
            'op'      => $op,
            'level'   => $level,
            // снимок поля ДО (null для вложенных списков → откат недоступен).
            'oldRows' => $oldRows,
        ]);
    }

    /**
     * Откат row-операции: восстановить ВСЁ поле-список к снимку ДО операции
     * (значение из истории). Прямая замена значения поля в секции — без
     * лексиконизации/перекодирования (снимок пишется тем же форматом, что был).
     * Только top-level список (address без path).
     */
    public function restoreRows(array $address, $rowsValue): array
    {
        $level    = (string)($address['level'] ?? 'resource');
        $resource = $this->resolveLevelResource($level, (int)($address['resourceId'] ?? 0));
        if (!$resource) {
            return $this->result(false, 'target resource for level "' . $level . '" not found');
        }
        $config = json_decode((string)$resource->getTVValue($this->configTvName), true);
        if (!is_array($config)) {
            return $this->result(false, 'invalid mpc_config for level "' . $level . '"');
        }
        $section     = (string)($address['section'] ?? '');
        $parentField = (string)($address['parentField'] ?? '');
        if ($parentField === '') {
            return $this->result(false, 'parentField required for row restore');
        }
        $found = false;
        foreach ($config as &$s) {
            if (is_array($s) && (($s['section_name'] ?? null) === $section || ($s['MIGX_formname'] ?? null) === $section)) {
                $s[$parentField] = $rowsValue; // точный снимок поля ДО операции
                $found = true;
                break;
            }
        }
        unset($s);
        if (!$found) {
            return $this->result(false, 'section "' . $section . '" not found');
        }
        if (!method_exists($resource, 'setTVValue')) {
            return $this->result(false, 'setTVValue unavailable on resource');
        }
        $resource->setTVValue($this->configTvName, json_encode($config, JSON_UNESCAPED_UNICODE));
        $this->afterSave($resource, [
            'type'      => 'row',
            'op'        => 'restore',
            'level'     => $level,
            'section'   => $section,
            'fieldName' => $parentField,
        ]);
        return $this->result(true, 'restored', ['type' => 'row', 'level' => $level]);
    }

    /** @var LevelResolver|null */
    private $levelResolver;

    /**
     * Резолвит ресурс-носитель mpc_config для уровня. Логика вынесена в
     * {@see LevelResolver}; метод сохранён делегатом (зовётся из write-путей).
     */
    private function resolveLevelResource(string $level, int $resourceId)
    {
        if ($this->levelResolver === null) {
            $this->levelResolver = new LevelResolver($this->modx, (int)$this->staticBlocksPageId);
        }
        return $this->levelResolver->resolve($level, $resourceId);
    }

    /**
     * Прочитать декодированный mpc_config указанного уровня (read-only).
     *
     * Нужен редактору (mpcVE) для правки СКРЫТЫХ полей: те, что вырезаны из
     * страницы (`data-mpc-remove`) или вспомогательные — DOM-маркера не имеют,
     * но значение в конфиге есть. Возвращаем весь конфиг секций уровня, фронт
     * сам вычитает уже видимые поля. Переиспользует резолв уровня и имя TV —
     * единый источник правды с записью. Запись идёт прежним путём
     * (`writeConfigField` через address parentField/idx/fieldName).
     *
     * @return array ['success'=>bool,'message'=>string,'data'=>['config'=>array]]
     */
    public function readConfig(string $level, int $resourceId): array
    {
        $resource = $this->resolveLevelResource($level, $resourceId);
        if (!$resource) {
            return $this->result(false, 'target resource for level "' . $level . '" not found');
        }

        $json = (string)$resource->getTVValue($this->configTvName);
        if ($json === '') {
            return $this->result(true, 'empty', ['config' => []]);
        }

        $config = json_decode($json, true);
        if (!is_array($config)) {
            return $this->result(false, 'invalid mpc_config JSON for level "' . $level . '"');
        }

        return $this->result(true, 'ok', ['config' => $config]);
    }

    /**
     * Записать ВЕСЬ массив секций уровня (RAW, без лексикон-логики). Нужен для
     * структурных операций над секциями (порядок/видимость/статичность): эти
     * поля — служебные (position/hide_section/is_static), их НЕЛЬЗЯ гонять через
     * writeConfigField (он бы лексиконизировал значение в ключ). Сбрасывает кэш
     * как точечная запись (afterSave).
     *
     * @param array $config список секций (numeric array объектов)
     */
    public function saveConfig(string $level, int $resourceId, array $config): array
    {
        $resource = $this->resolveLevelResource($level, $resourceId);
        if (!$resource) {
            return $this->result(false, 'target resource for level "' . $level . '" not found');
        }
        if (!method_exists($resource, 'setTVValue')) {
            return $this->result(false, 'setTVValue unavailable on resource');
        }
        $json = json_encode(array_values($config), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $resource->setTVValue($this->configTvName, $json);
        $this->afterSave($resource, ['type' => 'config', 'level' => $level]);
        return $this->result(true, 'saved', ['level' => $level]);
    }

    /**
     * Секция страницы в том виде, в каком её будет менять запись с признаком
     * `isolate`, и страницы, с которых она берётся. Ничего не записывает.
     *
     * @return array{sources:int[],section:array}
     * @throws Support\WriteRefused секции нет или её нельзя править на этой странице
     */
    public function inspectSection(int $rid, string $section): array
    {
        $copy = $this->isolation()->prepare($rid, $section);
        return ['sources' => $copy->sources, 'section' => $copy->section];
    }

    /**
     * Запись процессором: сбой на любом шаге возвращает прежние mpc_config и словари.
     *
     * @param callable(FieldWriter): array $write
     */
    public function guarded(int $rid, callable $write): array
    {
        return $this->isolation()->storage()->guard($rid, fn(): array => $write($this));
    }

    /** Процессору отказ базы виден сразу, до события mpcOnFieldSave; редактор пишет как раньше. */
    private function storeConfig($resource, array $address, string $json): void
    {
        if (empty($address['isolate'])) {
            $resource->setTVValue($this->configTvName, $json);
        } elseif (!$this->isolation()->storage()->put($resource, $json)) {
            throw new Support\WriteRefused('storage');
        }
    }

    private function isolation(): Support\SectionIsolation
    {
        return $this->isolationInstance ??= new Support\SectionIsolation(
            $this->modx,
            new LevelResolver($this->modx, $this->staticBlocksPageId),
            $this->lexiconWriter(),
            $this->lexProps + [
                'staticBlocksPageId' => $this->staticBlocksPageId,
                'commonConfigTvName' => $this->configTvName,
                'useLexicons'        => $this->useLexicons,
                'cascade'            => $this->cascade,
            ]
        );
    }

    private function lexiconWriter(): LexiconWriter
    {
        if ($this->lexWriterInstance === null) {
            $this->lexWriterInstance = new LexiconWriter($this->modx, $this->lexProps);
        }
        return $this->lexWriterInstance;
    }

    /**
     * Карта лексикона уровня {key:value} для показа ЗНАЧЕНИЙ (не ключей) в панели
     * скрытых полей. Пусто, если лексиконы выключены или файла/секции нет.
     */
    public function readLexicons(string $level, int $resourceId): array
    {
        if (!$this->useLexicons) {
            return [];
        }
        $resource = $this->resolveLevelResource($level, $resourceId);
        if (!$resource) {
            return [];
        }
        $writer = $this->lexiconWriter();
        return $writer->all($writer->identifier((int)$resource->get('id')));
    }

    /**
     * Хук mpcOnFieldSave + инвалидация кэша (resource-context + parsed/) после
     * успешной записи. Кэш-логика вынесена в {@see CacheInvalidator}.
     */
    private function afterSave(object $resource, array $address): void
    {
        $rid = (int)$resource->get('id');
        $this->modx->invokeEvent('mpcOnFieldSave', [
            'resourceId' => $rid,
            'address'    => $address,
        ]);

        (new CacheInvalidator($this->modx))->invalidate($resource, (string)($address['level'] ?? 'resource'));
    }

    private function result(bool $success, string $message, array $data = []): array
    {
        return ['success' => $success, 'message' => $message, 'data' => $data];
    }
}
