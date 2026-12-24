<?php

namespace MpcVEServices\Handlers;

use MpcVEServices\Mpcve;
use MpcVEServices\Handlers\Support\FileRules;
use MpcVEServices\Handlers\Support\MediaLibrary;
use MpcVEServices\Handlers\Support\SafeDownloader;
use MpcVEServices\Handlers\Support\SvgCleaner;
use MpcServices\Handlers\Support\FileName;

/**
 * Мини-файловый менеджер редактора поверх modMediaSource: навигация по папкам,
 * листинг, CRUD папок/файлов и загрузка в текущую папку. Используется редакторами
 * медиа/картинок («Выбрать существующий» рядом с «Загрузить») и TV-полем file.
 *
 * Работает РОВНО с одним источником — выделенным источником mpc (настройка
 * `mpc_media_source`, тот же, что у грабера; fallback — `default_media_source`).
 * Источник из запроса НЕ принимается: редактор ограничен медиа-папкой mpc, а не
 * всей файловой системой сайта.
 *
 * Доступ уже проверен на уровне коннектора (право mpcve_edit). Поэтому файловые
 * права самого источника принудительно включаются (иначе getContainerList
 * фильтрует выдачу по mgr-правам, которых у пользователя нет в web-контексте).
 *
 * upload() обслуживает И файловый менеджер (явный `path`), И загрузку из
 * редакторов (image/media/picture — без `path` → каноническая папка по accept).
 *
 * Пути-токены — ОТНОСИТЕЛЬНЫЕ базе источника (поле `id` ноды getContainerList).
 * Большинство методов источника принимают их через getBases() как есть; ИСКЛЮЧЕНИЕ
 * — removeContainer(), который зовёт fileHandler->make($path) напрямую (нужен
 * АБСОЛЮТНЫЙ путь) → для удаления папки склеиваем getBasePath() + относительный путь.
 */
class FileManagerHandler
{
    /** Файловые права источника, которые включаем после доверенной проверки. */
    private const GRANT_PERMS = [
        'directory_list', 'directory_create', 'directory_remove', 'directory_update',
        'file_list', 'file_remove', 'file_update', 'file_upload', 'file_create', 'file_view',
    ];

    private \modX $modx;
    private Mpcve $mpcve;
    private MediaLibrary $lib;

    public function __construct(\modX $modx, Mpcve $mpcve)
    {
        $this->modx  = $modx;
        $this->mpcve = $mpcve;
        $this->lib   = new MediaLibrary($modx);
    }

    /** Листинг папки источника: подпапки + файлы (с фильтром по accept). */
    public function list(array $request): array
    {
        $source = $this->getSource();
        if (!$source) {
            return $this->err($this->modx->lexicon('mpcve_err_source'));
        }
        $path   = $this->cleanPath((string)($request['path'] ?? ''));
        $accept = (string)($request['accept'] ?? 'any');

        $ls = $source->getContainerList($path);
        $dirs = [];
        $files = [];
        foreach ((array)$ls as $node) {
            $type = (string)($node['type'] ?? '');
            if ($type === 'dir') {
                $dirs[] = ['name' => (string)$node['text'], 'path' => (string)$node['id']];
            } elseif ($type === 'file') {
                $ext = strtolower((string)pathinfo((string)$node['text'], PATHINFO_EXTENSION));
                if (!$this->acceptExt($ext, $accept)) {
                    continue;
                }
                // URL — от КОРНЯ сайта (getObjectUrl: getBaseUrl=urlAbsolute + путь),
                // ровно как пишет грабер. Поле getContainerList['url'] строится от
                // «сырого» baseUrl (без ведущего слэша) → как src на вложенной
                // странице резолвится относительно её URL и ломается. В поле всегда
                // кладём root-anchored путь.
                $files[] = [
                    'name'  => (string)$node['text'],
                    'path'  => (string)$node['id'],
                    'url'   => (string)$source->getObjectUrl((string)$node['id']),
                    'ext'   => $ext,
                    'image' => in_array($ext, MediaLibrary::IMAGE_EXT, true),
                ];
            }
        }

        return [
            'success' => true,
            'message' => '',
            'data'    => [
                'path'     => $path,
                'dirs'     => $dirs,
                'files'    => $files,
                'sourceId' => (int)$source->get('id'),
            ],
        ];
    }

    /** Создать папку в текущем каталоге. */
    public function mkdir(array $request): array
    {
        $source = $this->getSource();
        if (!$source) {
            return $this->err($this->modx->lexicon('mpcve_err_source'));
        }
        $parent = $this->cleanPath((string)($request['path'] ?? ''));
        $raw    = trim((string)($request['name'] ?? ''));
        if ($raw === '') {
            return $this->err($this->modx->lexicon('mpcve_fm_err_name'));
        }
        // Папка — через единую точку (kind=dir → snake_case): раньше здесь стоял
        // локальный sanitize, сохранявший Unicode и регистр, и кириллица с
        // пробелами доезжала до диска в обход naming convention проекта.
        $name = FileName::forFolder($this->modx, $raw, [
            'directory' => $parent,
            'context'   => FileName::CTX_FM_MKDIR,
        ]);
        $ok = $source->createContainer($name, $parent === '' ? '/' : $parent);
        return $ok
            ? $this->ok($this->modx->lexicon('mpcve_fm_created'))
            : $this->err($this->sourceErr($source));
    }

    /** Переименовать файл или папку (kind=dir|file). */
    public function rename(array $request): array
    {
        $source = $this->getSource();
        if (!$source) {
            return $this->err($this->modx->lexicon('mpcve_err_source'));
        }
        $path = $this->cleanPath((string)($request['path'] ?? ''));
        $raw  = trim((string)($request['name'] ?? ''));
        $kind = (string)($request['kind'] ?? 'file');
        if ($path === '' || $raw === '') {
            return $this->err($this->modx->lexicon('mpcve_fm_err_name'));
        }
        // Файл нельзя переименовать в исполняемое расширение (image.jpg → shell.php).
        // Проверяем ДО нормализации: она схлопнула бы точки и превратила отказ в
        // молчаливое переименование в 'shell-php.jpg'.
        if ($kind !== 'dir' && MediaLibrary::isBlockedName($raw)) {
            return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
        }
        // Та же единая точка, что у загрузки: переименование не должно быть щелью,
        // через которую в источник попадает имя вне naming convention.
        $name = $kind === 'dir'
            ? FileName::forFolder($this->modx, $raw, [
                'directory' => $path,
                'context'   => FileName::CTX_FM_RENAME,
            ])
            : FileName::forFileName($this->modx, $raw, [
                'directory' => $path,
                'context'   => FileName::CTX_FM_RENAME,
            ]);
        if ($kind !== 'dir') {
            $name = FileRules::renamed($path, $name);
            if ($name === null) {
                return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
            }
        }
        $ok = $kind === 'dir'
            ? $source->renameContainer($path, $name)
            : $source->renameObject($path, $name);
        return $ok
            ? $this->ok($this->modx->lexicon('mpcve_fm_renamed'))
            : $this->err($this->sourceErr($source));
    }

    /** Удалить файл или папку (kind=dir|file). */
    public function remove(array $request): array
    {
        $source = $this->getSource();
        if (!$source) {
            return $this->err($this->modx->lexicon('mpcve_err_source'));
        }
        $path = $this->cleanPath((string)($request['path'] ?? ''));
        $kind = (string)($request['kind'] ?? 'file');
        if ($path === '') {
            return $this->err($this->modx->lexicon('mpcve_fm_err_name'));
        }
        if ($kind === 'dir') {
            // removeContainer() резолвит путь через make() (нужен абсолютный),
            // в отличие от прочих методов, работающих от getBases().
            $ok = $source->removeContainer(rtrim($source->getBasePath(), '/') . '/' . ltrim($path, '/'));
        } else {
            $ok = $source->removeObject($path);
        }
        return $ok
            ? $this->ok($this->modx->lexicon('mpcve_fm_removed'))
            : $this->err($this->sourceErr($source));
    }

    /**
     * Загрузить файл. Целевая папка — `path` из запроса (drag-drop шлёт папку
     * текущего файла поля; менеджер — открытую папку). accept ограничивает типы.
     * Единое ядро MediaLibrary: блок-лист + mime, гибридная защита «тип ↔ папка»,
     * SVG-санитайз, дедуп+авто-суффикс (без молчаливой перезаписи).
     */
    public function upload(array $request): array
    {
        $source = $this->getSource();
        if (!$source) {
            return $this->err($this->modx->lexicon('mpcve_err_source'));
        }
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->err($this->modx->lexicon('mpcve_err_upload'));
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return $this->err($this->modx->lexicon('mpcve_err_upload'));
        }

        $maxBytes = (int)$this->modx->getOption('mpcve_max_upload', null, 10 * 1024 * 1024);
        if ($maxBytes > 0 && (int)($file['size'] ?? 0) > $maxBytes) {
            return $this->err($this->modx->lexicon('mpcve_err_upload_size'));
        }

        $accept = (string)($request['accept'] ?? 'any');
        $tmp    = (string)$file['tmp_name'];
        $ext    = MediaLibrary::extOf((string)$file['name']);
        // accept=any пропускал любое расширение → блок-лист исполняемых ОБЯЗАТЕЛЕН
        // независимо от accept; MIME содержимого тоже не должен быть скриптом.
        if (!$this->acceptExt($ext, $accept) || MediaLibrary::isBlockedName((string)$file['name'])
            || !FileRules::isStorable($ext) || !FileRules::isPassiveContent($tmp, $ext)
            || !MediaLibrary::mimeNotExecutable($tmp)) {
            return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
        }
        // Содержимое действительно того типа, что заявлено расширением (поддельный
        // .jpg, не являющийся картинкой, отклоняем — то же делал ImageUploadHandler).
        $typeKey = MediaLibrary::typeKeyOfExt($ext);
        if ($typeKey === 'images' && !MediaLibrary::isImageContent($tmp, $ext)) {
            return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
        }
        if (($typeKey === 'videos' || $typeKey === 'audios')
            && !MediaLibrary::isMediaContent($tmp, $typeKey === 'videos' ? 'video' : 'audio')) {
            return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
        }

        // Папка: менеджер шлёт явный `path` (даже '' = корень); редактор папку не
        // указывает → каноническая папка типа из mpc_download_paths (по accept), как
        // раньше делал ImageUploadHandler по kind. Различаем по наличию ключа.
        if (array_key_exists('path', $request)) {
            $cleanDir = $this->cleanPath((string)$request['path']);
        } else {
            $cleanDir = $this->cleanPath($this->lib->canonicalDir(MediaLibrary::typeKeyOfAccept($accept)));
        }
        // Гибридная защита: в каноническую папку типа (images/videos/audios из
        // mpc_download_paths) нельзя класть файл другого типа.
        if (!$this->lib->typeFitsDir($ext, $cleanDir)) {
            return $this->err($this->modx->lexicon('mpcve_fm_err_type_dir'));
        }

        // SVG исполняется браузером → stored XSS. Нативный путь перемещает СЫРОЙ
        // tmp-файл (move_uploaded_file), поэтому очищенный контент пишем обратно в
        // tmp ДО перемещения; is_uploaded_file после перезаписи остаётся истинным.
        if ($ext === 'svg') {
            $svg = SvgCleaner::clean((string)file_get_contents($tmp));
            if ($svg === null) {
                return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
            }
            file_put_contents($tmp, $svg);
        }

        $dir  = $cleanDir === '' ? '' : rtrim($cleanDir, '/') . '/';
        $base = FileName::forFile($this->modx, (string)pathinfo((string)$file['name'], PATHINFO_FILENAME), [
            'extension' => $ext,
            'directory' => $dir,
            'context'   => FileName::CTX_EDITOR_UPLOAD,
        ]);
        // Дедуп ПОСЛЕ нормализации и события: имя, назначенное проектом, тоже не
        // должно затирать чужой файл. Раньше ручная загрузка полагалась на
        // upload_check_exists ядра и при коллизии отдавала ошибку, тогда как
        // загрузка по URL молча давала -2/-3 — теперь поведение одно.
        $desired = $this->uniqueName($source, $dir, $base, $ext);

        // Имя задаёт mpc; финальное имя/URL после возможной конвертации резолвим от
        // источника (resolveUploaded: pred + base.<thumbnailType>).
        $files = ['file' => array_merge($file, ['name' => $desired])];
        MediaLibrary::ensureContainer($source, $dir);
        if ($source->uploadObjectsToContainer($dir, $files) === false) {
            return $this->err($this->sourceErr($source) ?: $this->modx->lexicon('mpcve_err_upload'));
        }

        $res = MediaLibrary::resolveUploaded($source, $dir, $desired);
        return [
            'success' => true,
            'message' => $this->modx->lexicon('mpcve_uploaded'),
            'data'    => ['url' => $res['url'], 'path' => $res['path']],
        ];
    }

    /**
     * Скачать файл по внешнему URL и положить в источник — «вставил ссылку →
     * скачалось» в редакторе. Тот же механизм, что у грабера вёрстки
     * (RemoteMediaIngestor: SSRF-гард, таймаут, лимит размера, нативные события
     * → плагины-конвертеры). Валидация типа/контента — тем же ядром MediaLibrary,
     * что и ручной upload(). Ответ идентичен upload(): {url, path}.
     *
     * Синхронно с жёсткими лимитами: таймаут скачивания (mpcve_url_download_timeout)
     * заведомо меньше серверного, размер ≤ mpcve_max_upload. Тяжёлое/медленное —
     * понятная ошибка «загрузите вручную», без зависания фронта.
     */
    public function downloadUrl(array $request): array
    {
        if (!(bool)$this->modx->getOption('mpcve_url_download_enabled', null, true)) {
            return $this->err($this->modx->lexicon('mpcve_err_url_disabled'));
        }
        $source = $this->getSource();
        if (!$source) {
            return $this->err($this->modx->lexicon('mpcve_err_source'));
        }

        $url    = trim((string)($request['url'] ?? ''));
        $accept = (string)($request['accept'] ?? 'any');
        if ($url === '' || stripos($url, 'http') !== 0) {
            return $this->err($this->modx->lexicon('mpcve_err_url_invalid'));
        }

        $maxBytes = (int)$this->modx->getOption('mpcve_max_upload', null, 10 * 1024 * 1024);
        $timeout  = (int)$this->modx->getOption('mpcve_url_download_timeout', null, 20);
        $ingestor = new \MpcServices\Handlers\Media\RemoteMediaIngestor($this->modx, [
            'maxBytes'       => $maxBytes,
            'timeout'        => $timeout,
            'connectTimeout' => min(10, max(1, $timeout)),
        ]);

        $loader  = new SafeDownloader($maxBytes, $timeout);
        $content = $loader->fetch($url);
        if ($content === null || $content === '') {
            return $this->err($this->urlErrLexicon($loader->error));
        }

        // Расширение: из имени в URL; если нет/не подходит под accept — по Content-Type
        // ответа, ограничив допустимыми для accept расширениями редактора.
        $urlPath  = (string)(parse_url($url, PHP_URL_PATH) ?: '');
        $origBase = (string)pathinfo($urlPath, PATHINFO_FILENAME);
        $ext      = MediaLibrary::extOf($urlPath);
        if ($ext === '' || !$this->acceptExt($ext, $accept) || !FileRules::isStorable($ext)) {
            $ext = $this->extByContentType($loader->contentType, $accept);
        }
        if ($ext === '' || !$this->acceptExt($ext, $accept) || !FileRules::isStorable($ext)
            || MediaLibrary::isBlockedName('x.' . $ext) || FileRules::isActiveType($loader->contentType, $ext)) {
            return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
        }

        if (!$ingestor->isAllowedContent($content)) {
            return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
        }

        // Валидация содержимого ТЕМ ЖЕ ядром, что у ручной загрузки: пишем во tmp,
        // прогоняем mime/getimagesize, санитайзим SVG. tmp удаляем в finally.
        $tmp = (string)tempnam(sys_get_temp_dir(), 'mpcve_dl_');
        try {
            file_put_contents($tmp, $content);

            if (!MediaLibrary::mimeNotExecutable($tmp) || !FileRules::isPassiveContent($tmp, $ext)) {
                return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
            }
            $typeKey = MediaLibrary::typeKeyOfExt($ext);
            if ($typeKey === 'images' && !MediaLibrary::isImageContent($tmp, $ext)) {
                return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
            }
            if (($typeKey === 'videos' || $typeKey === 'audios')
                && !MediaLibrary::isMediaContent($tmp, $typeKey === 'videos' ? 'video' : 'audio')) {
                return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
            }
            if ($ext === 'svg') {
                $content = SvgCleaner::clean($content);
                if ($content === null) {
                    return $this->err($this->modx->lexicon('mpcve_err_upload_ext'));
                }
            }

            // Папка: явный path (менеджер) или каноническая по accept (редактор) —
            // та же логика, что в upload().
            if (array_key_exists('path', $request)) {
                $cleanDir = $this->cleanPath((string)$request['path']);
            } else {
                $cleanDir = $this->cleanPath($this->lib->canonicalDir(MediaLibrary::typeKeyOfAccept($accept)));
            }
            if (!$this->lib->typeFitsDir($ext, $cleanDir)) {
                return $this->err($this->modx->lexicon('mpcve_fm_err_type_dir'));
            }

            $dir     = $cleanDir === '' ? '' : rtrim($cleanDir, '/') . '/';
            $base    = FileName::forFile($this->modx, $origBase, [
                'extension' => $ext,
                'directory' => $dir,
                'context'   => FileName::CTX_EDITOR_URL,
            ]);
            $desired = $this->uniqueName($source, $dir, $base, $ext);

            // Запись + нативные события (конвертеры) + резолв финального URL.
            $res = $ingestor->store($source, $dir, $desired, $content, null, FileName::CTX_EDITOR_URL);
            if ($res === null) {
                return $this->err($this->sourceErr($source) ?: $this->modx->lexicon('mpcve_err_upload'));
            }

            return [
                'success' => true,
                'message' => $this->modx->lexicon('mpcve_uploaded'),
                'data'    => ['url' => $res['url'], 'path' => $res['path']],
            ];
        } finally {
            @unlink($tmp);
        }
    }

    /** Допустимые расширения редактора для accept (для детекта по Content-Type). */
    private function acceptExtList(string $accept): array
    {
        switch ($accept) {
            case 'image': return MediaLibrary::IMAGE_EXT;
            case 'video': return MediaLibrary::VIDEO_EXT;
            case 'audio': return MediaLibrary::AUDIO_EXT;
            case 'media': return array_merge(MediaLibrary::IMAGE_EXT, MediaLibrary::VIDEO_EXT, MediaLibrary::AUDIO_EXT);
            default:      return array_merge(MediaLibrary::IMAGE_EXT, MediaLibrary::VIDEO_EXT, MediaLibrary::AUDIO_EXT);
        }
    }

    /**
     * Имя без молчаливой перезаписи: при коллизии на диске добавляем -2, -3…
     * (createObject перетёр бы одноимённый файл — в отличие от нативного upload
     * с upload_check_exists). Проверка по basePath источника.
     */
    private function uniqueName($source, string $dir, string $base, string $ext): string
    {
        $absDir = method_exists($source, 'getBasePath')
            ? rtrim((string)$source->getBasePath(), '/') . '/' . ltrim($dir, '/')
            : '';
        $name = $base . '.' . $ext;
        if ($absDir === '' || !is_file($absDir . $name)) {
            return $name;
        }
        for ($i = 2; $i <= 999; $i++) {
            $candidate = $base . '-' . $i . '.' . $ext;
            if (!is_file($absDir . $candidate)) {
                return $candidate;
            }
        }
        return $base . '-' . uniqid() . '.' . $ext;
    }

    /** Расширение по Content-Type ответа среди допустимых для accept; '' — не определить. */
    private function extByContentType(string $contentType, string $accept): string
    {
        $mime = strtolower(trim(explode(';', $contentType)[0]));
        $map  = \MpcServices\Handlers\Media\RemoteMediaIngestor::loadMimeToExt($this->modx);
        $ext  = $map[$mime] ?? '';
        $ext  = strtolower((string)(is_array($ext) ? reset($ext) : $ext));
        return in_array($ext, $this->acceptExtList($accept), true) ? $ext : '';
    }

    /** Код ошибки скачивания → лексикон для тоста. */
    private function urlErrLexicon(string $code): string
    {
        $keys = [
            SafeDownloader::ERR_UNSAFE   => 'mpcve_err_url_unsafe',
            SafeDownloader::ERR_TOOLARGE => 'mpcve_err_url_toolarge',
            SafeDownloader::ERR_HTTP     => 'mpcve_err_url_http',
        ];
        return $this->modx->lexicon($keys[$code] ?? 'mpcve_err_url_failed');
    }

    /**
     * Папка внутри источника, где лежит файл по его URL (обратное к getObjectUrl).
     * Фронт зовёт перед открытием менеджера/загрузкой, чтобы стартовать в папке
     * текущего значения поля. Не резолвится → '' (корень).
     */
    public function locate(array $request): array
    {
        $source = $this->getSource();
        if (!$source) {
            return $this->err($this->modx->lexicon('mpcve_err_source'));
        }
        $path = $this->cleanPath(MediaLibrary::folderOfUrl($source, (string)($request['url'] ?? '')));
        return [
            'success' => true,
            'message' => '',
            'data'    => ['path' => $path, 'sourceId' => (int)$source->get('id')],
        ];
    }

    /**
     * Выделенный источник mpc (mpc_media_source → default_media_source) с
     * принудительно включёнными файловыми правами и контекстом (нужен
     * getContainerList для построения ссылок/превью). Источник один и тот же
     * для грабера и файлового менеджера.
     */
    private function getSource(): ?\modMediaSource
    {
        $id = (int)$this->modx->getOption('mpc_media_source', null, 0);
        if (!$id) {
            $id = (int)$this->modx->getOption('default_media_source', null, 1);
        }
        $this->modx->loadClass('sources.modMediaSource');
        /** @var \modMediaSource|null $source */
        $source = \modMediaSource::getDefaultSource($this->modx, $id);
        if (!$source) {
            return null;
        }
        // hideTooltips — не строить phpthumb-qtip (нам превью даёт сам url файла).
        $source->setRequestProperties(['hideTooltips' => true]);
        $source->initialize();
        $source->ctx = $this->modx->context;
        foreach (self::GRANT_PERMS as $p) {
            $source->permissions[$p] = true;
        }
        return $source;
    }

    // Политика имён, блок-лист и чистка путей НЕ дублируются здесь: они живут в
    // MediaLibrary (а через неё — в единой точке mpc FileName), иначе копии
    // расходятся при правке одной из них. Обёртки оставлены ради читаемости
    // вызовов внутри хендлера.

    private function acceptExt(string $ext, string $accept): bool
    {
        return MediaLibrary::acceptExt($ext, $accept);
    }

    /** Защита от обхода каталога вверх + нормализация слэшей. */
    private function cleanPath(string $path): string
    {
        return MediaLibrary::cleanPath($path);
    }

    private function sourceErr($source): string
    {
        return method_exists($source, 'getErrors') ? trim(implode('; ', (array)$source->getErrors())) : '';
    }

    private function ok(string $message): array
    {
        return ['success' => true, 'message' => $message, 'data' => []];
    }

    private function err(string $message): array
    {
        return ['success' => false, 'message' => $message ?: 'file manager error', 'data' => []];
    }
}
