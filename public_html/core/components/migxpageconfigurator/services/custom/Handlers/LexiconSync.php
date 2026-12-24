<?php

namespace MpcServices\Handlers;

use MpcServices\Helpers\Logging;

use MpcServices\Handlers\Lexicon\LexiconLock;
use MpcServices\Handlers\Support\PathName;

/**
 * Синхронизация лексикон-ключей между языками + ведение списка непереведённых
 * ({@see PendingTranslations}). ЕДИНЫЙ сервис для нарезки и редактора:
 *
 *  - нарезка вызывает {@see syncResource()} на каждый ресурс (полный набор
 *    ключей дефолтного языка → во все языки, новые ключи → pending);
 *  - редактор (FieldWriter) вызывает {@see syncKey()} при сохранении одного
 *    значения: перевод (не дефолтный язык) снимает ключ с pending; новый
 *    оригинал (дефолтный язык) распространяет ключ-плейсхолдер по языкам + pending.
 *
 * Значения приходят уже очищенными (из файла дефолтного языка либо после
 * LexiconWriter::set) — повторный sanitize не нужен, файл пишется безопасным
 * var_export.
 */
class LexiconSync
{
    private string $baseLexiconPath;
    private string $defaultLang;
    /** @var string[] */
    private array $languages;
    private PendingTranslations $pending;
    /** Логгер: молчаливая потеря перевода — главный дефект этого сервиса (#2609-156). */
    private ?Logging $logging;
    private \MpcServices\Handlers\Lexicon\LexiconStore $store;

    /**
     * @param string   $baseLexiconPath абсолютный путь к корню лексиконов (…/lexicon/)
     * @param string   $defaultLang     культура языка по умолчанию
     * @param string[] $languages       все доступные языки (mpc_available_languages)
     */
    public function __construct(string $baseLexiconPath, string $defaultLang, array $languages, ?Logging $logging = null)
    {
        $this->logging         = $logging;
        $this->baseLexiconPath = rtrim($baseLexiconPath, '/') . '/';
        $this->defaultLang     = $defaultLang;
        $this->languages       = array_values(array_filter(array_map('trim', $languages)));
        $this->pending         = new PendingTranslations($this->baseLexiconPath);
        $this->store           = new \MpcServices\Handlers\Lexicon\LexiconStore($this->baseLexiconPath);
    }

    /** Языки кроме дефолтного. */
    private function otherLanguages(): array
    {
        return array_values(array_diff($this->languages, [$this->defaultLang, '']));
    }

    /** Прочитать лексикон языка/ресурса (пусто, если файла нет). */
    private function readLexicon(string $lang, string $identifier): array
    {
        $_lang = [];
        $file  = $this->baseLexiconPath . \MpcServices\Handlers\Support\PathName::base($lang) . '/' . PathName::base($identifier) . '.inc.php';
        if (is_file($file)) {
            \MpcServices\Handlers\Lexicon\LexiconStore::forgetCompiled($file);
            include $file;
        }
        return is_array($_lang) ? $_lang : [];
    }

    /** Записать лексикон языка/ресурса (пустой набор → удалить файл). */
    private function writeLexicon(string $lang, string $identifier, array $entries): void
    {
        $dir  = $this->baseLexiconPath . \MpcServices\Handlers\Support\PathName::base($lang) . '/';
        $file = $dir . PathName::base($identifier) . '.inc.php';
        if (empty($entries)) {
            if (is_file($file)) {
                unlink($file);
            }
            return;
        }
        if (!is_dir($dir)) {
            \MpcServices\Handlers\Support\Dir::make($dir);
        }
        $content = '<?php' . PHP_EOL;
        foreach ($entries as $k => $v) {
            $content .= '$_lang[' . var_export((string)$k, true) . '] = '
                . var_export((string)$v, true) . ';' . PHP_EOL;
        }
        if (!\MpcServices\Handlers\Support\AtomicFile::write($file, $content)) {
            throw new \RuntimeException(\MpcServices\Handlers\Support\Texts::get('mpc_err_file_write', ['path' => $file]));
        }
    }

    /**
     * Полный синк одного ресурса (нарезка): набор ключей дефолтного языка
     * раскладывается по всем остальным языкам (существующие переводы сохраняются,
     * новых ключей значение = дефолтное как плейсхолдер), pending пересчитывается.
     *
     * @param string $identifier имя файла лексикона ресурса (alias/id)
     * @param array  $defaultLex полный набор key=>value дефолтного языка
     */
    public function syncResource(string $identifier, array $defaultLex): void
    {
        $this->store->withLock(function () use ($identifier, $defaultLex): void {
            if (empty($defaultLex)) {
                return;
            }
            foreach ($this->otherLanguages() as $lang) {
            $existing = $this->readLexicon($lang, $identifier);

            $out = [];
            foreach ($defaultLex as $k => $defVal) {
                $out[$k] = array_key_exists($k, $existing) ? $existing[$k] : $defVal;
            }
            // Ключ, который есть в переводе, но отсутствует в наборе дефолтного
            // языка, РАНЬШЕ выбрасывался молча: файл перевода пересобирался
            // строго по ключам дефолта. Так пропал сеанс правок контент-менеджера
            // в pl (#2609-156) — правка config-поля пишется только в файл своего
            // языка (FieldWriter::applyLexiconToConfigValue не зовёт syncKey), и
            // первая же нарезка сносила ключ. Теперь перевод сохраняется, а факт
            // расхождения уходит в лог: дефолтный язык ведёт себя так же
            // (LexiconManager::keepUntouchedKeys), удаление — отдельное явное
            // действие с бэкапом.
            foreach ($existing as $k => $v) {
                if (array_key_exists($k, $out)) {
                    continue;
                }
                $out[$k] = $v;
                $this->report(
                    'Ключ перевода сохранён: в дефолтном языке его нет',
                    ['lang' => $lang, 'file' => $identifier, 'key' => (string)$k, 'value' => $this->cut((string)$v)]
                );
            }
            $this->writeLexicon($lang, $identifier, $out);

                $this->pending->sync(
                $lang,
                $identifier,
                array_map('strval', array_keys($defaultLex)),
                array_map('strval', array_keys($existing))
                );
            }
        });
    }

    /** Строка в лог: молчаливых расхождений в словаре быть не должно. */
    private function report(string $message, array $context): void
    {
        if ($this->logging === null) {
            return;
        }
        $this->logging->write(__CLASS__, $message, $context, false, Logging::WARN, ['lexicon']);
    }

    /** Обрезка значения для лога: тексты секций бывают длиной в абзац. */
    private function cut(string $value): string
    {
        return mb_substr($value, 0, 200);
    }

    /**
     * Синхронизация одного ключа из редактора.
     *
     * @param string $identifier  имя файла лексикона ресурса
     * @param string $key         ключ лексикона
     * @param string $value       записанное значение (на дефолтном языке — оригинал)
     * @param string $currentLang язык, на котором сохраняли
     */
    public function syncKey(string $identifier, string $key, string $value, string $currentLang): void
    {
        $this->store->withLock(function () use ($identifier, $key, $value, $currentLang): void {
        // Перевод (не дефолтный язык) — значение уже записано в файл этого языка
        // вызывающим кодом; снимаем ключ с pending (переведено).
        if ($currentLang !== $this->defaultLang) {
            $this->pending->remove($currentLang, $identifier, $key);
        }

        // Плейсхолдер для дыр в остальных языках = значение ДЕФОЛТНОГО языка
        // (оригинал), а НЕ текущего: при правке ПЕРЕВОДА (currentLang != default)
        // ни дефолтный, ни прочие языки не должны получить этот перевод как своё
        // значение (был баг: добавил longtitle только в en → в ru попадал en).
        // Правят сам дефолтный → плейсхолдер = записанный оригинал. Если оригинала
        // в дефолте ещё нет (новое поле, seedDefaultOriginal пропустил пустой) —
        // плейсхолдер пустой (рендер покажет пусто, а не сырой ключ и не чужой язык).
        $placeholder = $value;
        if ($currentLang !== $this->defaultLang) {
            $defaultLex  = $this->readLexicon($this->defaultLang, $identifier);
            $placeholder = array_key_exists($key, $defaultLex) ? (string)$defaultLex[$key] : '';
        }

        // Ключ должен существовать во ВСЕХ остальных языках (включая дефолтный),
        // иначе язык без ключа рендерит сырой `mpc_resource_*`. Дыры заполняем
        // плейсхолдером; существующий перевод не трогаем. В pending кладём только
        // НЕ дефолтные языки (дефолт — оригинал, его не переводят).
        foreach (array_values(array_diff($this->languages, [$currentLang, ''])) as $lang) {
            $existing = $this->readLexicon($lang, $identifier);
            if (array_key_exists($key, $existing)) {
                continue;
            }
            $existing[$key] = $placeholder;
            $this->writeLexicon($lang, $identifier, $existing);

            if ($lang !== $this->defaultLang) {
                LexiconLock::run($this->baseLexiconPath, function () use ($lang, $identifier, $key): void {
                    $keys   = $this->pending->load($lang, $identifier);
                    $keys[] = $key;
                    $this->pending->save($lang, $identifier, $keys);
                });
            }
        }
        });
    }

    /**
     * Сохранить «оригинал» (старое значение колонки/TV) в словарь ДЕФОЛТНОГО языка,
     * если ключа там ещё нет. Нужно при ПЕРВОЙ лексиконизации поля, когда правят НЕ
     * дефолтный язык: иначе прежний текст дефолтного языка (лежал в колонке/TV)
     * затрётся ключом и потеряется. Дефолтный язык — оригинал, в pending не кладём.
     */
    public function seedDefaultOriginal(string $identifier, string $key, string $original): void
    {
        if ($original === '') {
            return;
        }
        $this->store->withLock(function () use ($identifier, $key, $original): void {
            $existing = $this->readLexicon($this->defaultLang, $identifier);
            if (array_key_exists($key, $existing)) {
                return;
            }
            $existing[$key] = $original;
            $this->writeLexicon($this->defaultLang, $identifier, $existing);
        });
    }
}
