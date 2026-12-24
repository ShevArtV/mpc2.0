<?php

/**
 * Тонкий фасад: оркестрирует специализированные подклассы из Grabber/.
 */

namespace MpcServices\Handlers;

use MpcServices\Handlers\Grabber\ContactUpdater;
use MpcServices\Handlers\Grabber\ContentParser;
use MpcServices\Handlers\Grabber\FieldValueExtractor;
use MpcServices\Handlers\Grabber\InformationUpdater;
use MpcServices\Handlers\Grabber\LexiconManager;
use MpcServices\Handlers\Grabber\MediaDownloader;
use MpcServices\Handlers\Grabber\SectionProcessor;
use MpcServices\Handlers\Grabber\TemplateUpdater;
use MpcServices\Handlers\Grabber\TvProvisioner;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class Grabber extends Base
{
    public bool  $updContent    = false;
    public bool  $fromPlugin    = false;
    public array $resourceValues = [];

    private string $fileName = '';

    private LexiconManager      $lexiconManager;
    private MediaDownloader     $mediaDownloader;
    private FieldValueExtractor $fieldValueExtractor;
    private ContentParser       $contentParser;
    private SectionProcessor    $sectionProcessor;
    private InformationUpdater  $informationUpdater;
    private ContactUpdater      $contactUpdater;
    private TemplateUpdater     $templateUpdater;
    private TvProvisioner       $tvProvisioner;

    // -----------------------------------------------------------------------
    // Обратная совместимость: $grabber->lexicons
    // -----------------------------------------------------------------------

    public function __get(string $name)
    {
        if ($name === 'lexicons') {
            return $this->lexiconManager->lexicons;
        }
        return null;
    }

    public function __set(string $name, $value): void
    {
        if ($name === 'lexicons') {
            $this->lexiconManager->lexicons = $value;
        }
    }

    /**
     * Ключи со значениями, записанные текущим прогоном (см.
     * `LexiconManager::getTouchedLexicons`). Нужны плагину сохранения ресурса:
     * `lexicons` несут ещё и предзагруженный с диска словарь статики целиком.
     */
    public function getTouchedLexicons(?string $rid = null): array
    {
        return $this->lexiconManager->getTouchedLexicons($rid);
    }

    /** Идёт ли нарезка в культуре перевода (не-web контекст). */
    public function isForeignCulture(): bool
    {
        return $this->lexiconManager->isForeignCulture();
    }

    /** Ключи, переведённые в культуре записи выше ресурса (тип, статика). */
    public function setCultureBaseline(array $keys): void
    {
        $this->lexiconManager->setCultureBaseline($keys);
    }

    // -----------------------------------------------------------------------
    // Инициализация
    // -----------------------------------------------------------------------

    protected function initialize(): void
    {
        parent::initialize();
        // excludeLexiconFields подгружается в Base::initialize() — он же
        // используется Cutter-ом через тот же путь.

        $downloadPaths = $this->modx->getOption('mpc_download_paths', '', ['images' => '', 'videos' => '', 'audios' => '', 'others' => '']);
        $downloadPaths = is_array($downloadPaths) ? $downloadPaths : (json_decode($downloadPaths, true) ?: []);

        // Карта MIME → расширение вынесена в файл (mpc_mime_to_ext_path), как
        // exclude_fields/exclude_lexicons — большой структурный список не место
        // в значении настройки. Путь относительный core/.
        $mimeToExtRel = $this->modx->getOption(
            'mpc_mime_to_ext_path',
            null,
            'components/migxpageconfigurator/elements/media/mime_to_ext.json'
        );
        $mimeToExtPath = $this->properties['corePath'] . $mimeToExtRel;
        $mimeToExt = [];
        if (file_exists($mimeToExtPath) && $mimeToExtRaw = file_get_contents($mimeToExtPath)) {
            $mimeToExt = json_decode($mimeToExtRaw, true) ?: [];
        }

        $this->properties = array_merge($this->properties, [
            'startPageId'             => $this->modx->getOption('site_start', null, 1),
            'phoneRegExp'             => $this->modx->getOption('mpc_phone_regexp', '', '/(\d)(\d{3})(\d{3})(\d{2})(\d{2})$/'),
            'phoneFormat'             => $this->modx->getOption('mpc_phone_format', '', '8 (\2) \3-\4-\5'),
            'downloadPaths'           => $downloadPaths,
            'mediaSourceId'           => (int)$this->modx->getOption('mpc_media_source', null, 0),
            'lexiconPath'             => $this->modx->getOption('mpc_lexicon_path', '', 'components/migxpageconfigurator/lexicon/'),
            'allowModxTags'           => $this->modx->getOption('mpc_allow_modx_tags', '', false),
            'downloadExtensions'      => explode(',', $this->modx->getOption('mpc_download_extensions', '', '')),
            'mimeToExt'               => $mimeToExt,
            'allowedTags'             => explode(',', $this->modx->getOption('mpc_allowed_tags', '', '')),
            'lexiconFilenameField'    => $this->modx->getOption('mpc_lexicon_filename_field', '', 'id'),
        ]);

        // migx-пакет регистрируется в Base::initialize() (PackageBootstrap::ensure).

        // LexiconManager создаётся первым — нужен для getResourceIdentifierById в initialize
        $this->lexiconManager = new LexiconManager($this->modx, $this->properties, $this->logging);

        if ($this->properties['useLexicons']) {
            $basePath = $this->properties['corePath']
                . $this->properties['lexiconPath']
                . $this->properties['defaultLanguageKey'] . '/';

            if (!file_exists($basePath)) {
                \MpcServices\Handlers\Support\Dir::make($basePath);
            }

            $staticId   = $this->lexiconManager->getResourceIdentifierById((int)$this->properties['staticBlocksPageId']);
            $contactsId = $this->lexiconManager->getResourceIdentifierById((int)$this->properties['contactsPageId']);

            $this->properties['basePathToLexiconFile']           = $basePath;
            $this->properties['staticBlocksPageLexiconFilename'] = $staticId;
            $this->properties['contactsPageLexiconFilename']     = $contactsId;

            $this->lexiconManager->updateProperties($this->properties);
            $this->lexiconManager->lexicons[$staticId]   = $this->lexiconManager->getLexicons($staticId, $basePath);
            $this->lexiconManager->lexicons[$contactsId] = $this->lexiconManager->getLexicons($contactsId, $basePath);
        }

        $this->mediaDownloader     = new MediaDownloader($this->modx, $this->properties);
        $this->fieldValueExtractor = new FieldValueExtractor($this->properties, $this->mediaDownloader, $this->lexiconManager, $this->parser);
        $this->contentParser       = new ContentParser($this->parser, $this->fieldValueExtractor);
        $this->sectionProcessor    = new SectionProcessor($this->modx, $this->properties, $this->parser, $this->contentParser, $this->lexiconManager, $this->mediaDownloader, $this->response);
        $this->informationUpdater  = new InformationUpdater($this->modx, $this->properties, $this->parser);
        $this->contactUpdater      = new ContactUpdater($this->modx, $this->properties, $this->parser, $this->fieldValueExtractor, $this->lexiconManager);
        $this->templateUpdater     = new TemplateUpdater($this->modx, $this->properties);
        $this->tvProvisioner       = new TvProvisioner($this->modx, $this->parser, $this->properties);

        if ($this->debug) {
            $this->logging->write(__METHOD__, 'Properties:', $this->properties);
        }
    }

    // -----------------------------------------------------------------------
    // Основной метод обработки
    // -----------------------------------------------------------------------

    public function handle(string $fileName): array
    {
        $this->fileName = $fileName;

        if ($this->debug) {
            $this->logging->write(__METHOD__, "Handle file $this->fileName");
        }

        if (!$html = $this->getFileContent($this->fileName)) {
            return $this->response->error(__METHOD__, "File $this->fileName is empty");
        }

        $this->informationUpdater->handleInformation($html, $this->updContent);
        $this->contactUpdater->handleContacts($html, $this->updContent);

        if (strpos($this->fileName, 'wrapper') === false) {
            if ($newResource = $this->templateUpdater->handleTemplate($html)) {
                $this->properties['resource'] = $newResource;
                $this->lexiconManager->updateProperties(['resource' => $newResource]);
                $this->sectionProcessor->properties['resource'] = $newResource;
            }
            // Автосоздание/синк TV из data-mpc-tv (шаблон — истина, владение по
            // категории). id шаблона провижионер берёт из заголовка сам; вне
            // вложенного if — чтобы шло и на ре-катах (handleTemplate может вернуть null).
            $this->tvProvisioner->provision($html);

            $this->sectionProcessor->properties['updContent'] = $this->updContent;
            $this->sectionProcessor->properties['fromPlugin']  = $this->fromPlugin;
            $this->sectionProcessor->properties['fileName']    = $this->fileName;
            $this->sectionProcessor->handleSections($html);
        }

        // Произвольные лексиконные ключи (data-mpc-lexicon="topic:key"): вырезаем
        // innerHtml в указанный топик. От ресурса НЕ зависят (топик задан в самом
        // маркере), поэтому граббим для ЛЮБОГО файла, включая wrapper.tpl —
        // глобальная обёртка тоже может нести data-mpc-lexicon (шапка/подвал).
        // Только на нарезке (не на сохранении ресурса плагином — fromPlugin).
        if (!$this->fromPlugin) {
            $this->handleArbitraryLexicons($html);
        }

        return $this->response->success(
            __METHOD__,
            "Processing of file $this->fileName is completed",
            ['resource' => $this->properties['resource']]
        );
    }

    /**
     * Вырезка произвольных лексиконных ключей `data-mpc-lexicon="topic:key"`.
     *
     * Аналог текстового data-mpc-field, но: (1) ключ/топик заданы автором в
     * маркере, привязки к секции/ресурсу нет; (2) вырезается innerHtml (вложенные
     * теги, не только текст) — после санитайза выживают только теги из allowedTags.
     * Значение пишем в файл топика дефолтного языка; syncOtherLanguages внутри
     * createLexicons раскидывает ключ-плейсхолдер по остальным языкам. Плейсхолдер
     * `##'key'|lexicon}` ставит каттер (он бежит вторым) — здесь только значение.
     *
     * Топик: явный из маркера, иначе первый из mpc_arbitrary_lexicon_topics. Без
     * топика писать некуда — пропускаем. Существующие ключи топика предзагружаем,
     * чтобы overwrite-запись не потеряла чужие ключи того же файла.
     */
    private function handleArbitraryLexicons(string $html): void
    {
        if (empty($this->properties['useLexicons'])) {
            return;
        }
        if (!$items = $this->getItems($html, '[data-mpc-lexicon]')) {
            return;
        }

        $topics   = $this->properties['arbitraryLexiconTopics'] ?? [];
        $default  = ArbitraryLexicon::defaultTopic($topics);
        $basePath = (string)($this->properties['basePathToLexiconFile'] ?? '');
        $map      = [];

        foreach ($items as $item) {
            // На секции data-mpc-lexicon — это ПРЕФИКС лексикона секции (давняя
            // семантика, см. SectionProcessor/PlaceholderProcessor), а не произвольный
            // ключ. Произвольные ключи — только на НЕ-секционных элементах.
            if ($item->hasAttribute('data-mpc-section')) {
                continue;
            }
            $parsed = ArbitraryLexicon::parse((string)$item->getAttribute('data-mpc-lexicon'));
            if ($parsed === null) {
                continue;
            }
            $topic = $parsed['topic'] !== '' ? $parsed['topic'] : $default;
            if ($topic === '') {
                if ($this->debug) {
                    $this->logging->write(__METHOD__, "Пропуск '{$parsed['key']}': топик не задан (mpc_arbitrary_lexicon_topics пуст)");
                }
                continue;
            }
            if (!isset($map[$topic])) {
                $map[$topic] = $this->lexiconManager->getLexicons($topic, $basePath);
            }
            $map[$topic][$parsed['key']] = $this->lexiconManager->sanitizeValue($item->innerHtml());
        }

        if (!empty($map)) {
            // overwrite=updContent — единая семантика с секциями: без `1`
            // существующие переводы/правки сохраняем, с `1` шаблон перезаписывает.
            $this->lexiconManager->createLexicons($map, !empty($this->updContent));
        }
    }

    /**
     * Прогнать ОДИН контакт-фрагмент (data-mpc-contact + data-mpc-cfield) через
     * ContactUpdater — для пер-полевой правки контакта из визуального редактора
     * (mpcVisualEditor → contact/save). Переиспользует всю логику грабера:
     * identity по data-mpc-key, лексиконы, мёрж в TV «Контакты».
     */
    public function handleContactsHtml(string $html): void
    {
        // Пер-полевая правка контакта пишет перевод в ТЕКУЩИЙ язык, а НЕ в
        // дефолтный, как полная нарезка. Без этого правка на en уходила в
        // ru-файл, а syncOtherLanguages раскидывала её по всем языкам («меняю en —
        // меняется ru; меняю ru — оба»). Язык берём тем же резолвером, что и
        // FieldWriter ({@see Support\Culture}): cultureKey контекста, cookie —
        // только если mpc её применяет и значение разрешено в контексте.
        // Для не-дефолтного языка: пишем в его lexicon-файл и НЕ синкаем
        // (skipLexiconSync) — перевод не должен течь в другие языки.
        if (!empty($this->properties['useLexicons'])) {
            $culture = Support\Culture::resolve($this->modx);
            $default = (string)$this->properties['defaultLanguageKey'];
            if ($culture !== '' && $culture !== $default) {
                $culturePath = $this->properties['corePath'] . $this->properties['lexiconPath'] . $culture . '/';
                if (!is_dir($culturePath)) {
                    \MpcServices\Handlers\Support\Dir::make($culturePath);
                }
                $this->properties['basePathToLexiconFile'] = $culturePath;
                $this->properties['skipLexiconSync'] = true;
                $this->lexiconManager->updateProperties($this->properties);
                // Перечитываем существующие переводы текущего языка (контакты), чтобы
                // overwrite-запись не потеряла чужие ключи этого же файла.
                $contactsId = (string)$this->properties['contactsPageLexiconFilename'];
                $this->lexiconManager->lexicons[$contactsId] = $this->lexiconManager->getLexicons($contactsId, $culturePath);
            }
        }
        $this->contactUpdater->handleContacts($html, true);
    }

    /**
     * Явно нацелить грабер на ресурс — носитель mpc_config (текущая страница).
     * Нужно для grab-from-HTML (визуальный редактор): edit-mode HTML не несёт
     * authoring-маркер `<!--##…##-->`, поэтому handleTemplate не переключит
     * ресурс, и его надо задать руками. Прокидываем в подхэндлеры, как это
     * делает handle() в ветке смены типа.
     */
    public function setTargetResource(\modResource $resource): void
    {
        $this->properties['resource'] = $resource;
        $this->lexiconManager->updateProperties(['resource' => $resource]);
        $this->sectionProcessor->properties['resource'] = $resource;
    }

    // -----------------------------------------------------------------------
    // Публичные прокси-методы (обратная совместимость)
    // -----------------------------------------------------------------------

    public function setCurrentSectionName(string $name): void
    {
        $this->mediaDownloader->setCurrentSectionName($name);
    }

    public function checkDownloadExtension(string $attrValue): string
    {
        return $this->mediaDownloader->checkDownloadExtension($attrValue);
    }

    public function download(string $url, string $path): string
    {
        return $this->mediaDownloader->download($url, $path);
    }

    public function downloadImage(string $attrValue, string $language = ''): string
    {
        return $this->mediaDownloader->downloadImage($attrValue, $language);
    }

    public function downloadVideo(string $attrValue, string $language = ''): string
    {
        return $this->mediaDownloader->downloadVideo($attrValue, $language);
    }

    public function downloadAudio(string $attrValue, string $language = ''): string
    {
        return $this->mediaDownloader->downloadAudio($attrValue, $language);
    }

    public function downloadFile(string $attrValue, string $type = 'others', string $language = ''): string
    {
        return $this->mediaDownloader->downloadFile($attrValue, $type, $language);
    }

    public function sanitizeValue(?string $value = ''): string
    {
        return $this->lexiconManager->sanitizeValue($value);
    }

    public function getLexicons(string $rid, string $basePath): array
    {
        return $this->lexiconManager->getLexicons($rid, $basePath);
    }

    public function getResourceIdentifierById(int $rid): string
    {
        return $this->lexiconManager->getResourceIdentifierById($rid);
    }

    public function createLexicons(array $allLexicons, ?bool $overwrite = null): void
    {
        // По умолчанию уважаем updContent: без `1` существующие переводы не перезаписываем.
        $this->lexiconManager->createLexicons($allLexicons, $overwrite ?? $this->updContent);
    }
}
