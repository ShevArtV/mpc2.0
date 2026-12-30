<?php

namespace MpcTests\Stubs;

/**
 * Сайт в памяти: страницы со своими mpc_config, контексты со своими настройками,
 * права, очередь записи. Словари — настоящие файлы в каталоге $core.
 */
class SiteStub extends ModxStub
{
    public $user;
    public $context;
    public $config = [];
    public $_systemConfig = [];
    /** @var array<int,ModxObjectStub> */
    public array $pages = [];
    /** @var array<string,array> контекст => настройки */
    public array $contexts = ['mgr' => [], 'web' => []];
    /** @var int[] */
    public array $noSave = [];
    /** @var int[] */
    public array $noRead = [];
    public array $schemas = [];
    public bool $permission = true;
    public bool $lockBusy = false;
    public array $locks = [];
    public array $refreshed = [];
    /** @var array<int,string> mpc_config в базе; объект страницы может помнить другое */
    public array $stored = [];
    /** @var (callable(int,string,int): (bool|string))|null запись TV: true — принята, false — отклонена, строка — сохранено это */
    public $database = null;
    /** Сколько раз писали TV */
    public int $writes = 0;
    /** Сколько раз читали TV запросом */
    public int $reads = 0;
    /** Базу нельзя прочитать */
    public bool $readDown = false;
    /** @var array[] адреса, о которых сообщило событие mpcOnFieldSave */
    public array $saved = [];
    /** Запрос очереди не выполняется */
    public bool $lockDown = false;

    public function __construct(string $core, array $settings = [])
    {
        parent::__construct();
        $this->_systemConfig = $this->config = $settings + [
            'core_path' => $core,
            'mpc_static_block_page_id' => 1,
            'mpc_use_lexicons' => true,
            'mpc_common_config_name' => 'mpc_config',
            'mpc_lexicon_path' => 'lexicon/',
            'mpc_lexicon_filename_field' => 'id',
            'mpc_translated_content' => 'text,image,poster,video,audio',
            'mpc_set_language_on_request' => false,
            'mpc_exclude_lexicons_filename' => '',
            'cultureKey' => 'ru',
            'dbname' => 'site',
            'table_prefix' => 'modx_',
        ];
        $this->context = $this->getContext('mgr');
        $this->user = new class {
            public bool $session = true;
            public function get($name) { return null; }
            public function isAuthenticated($context): bool { return $this->session; }
        };
        $this->cacheManager = new class($this) {
            private SiteStub $site;
            public function __construct(SiteStub $site) { $this->site = $site; }
            public function refresh(array $options = []): bool { $this->site->refreshed[] = $options; return true; }
        };
    }

    /** @param array|string $config секции или сырой текст поля */
    public function page(int $id, int $parent, int $template, $config, string $context = 'web'): void
    {
        $this->stored[$id] = is_string($config) ? $config : json_encode($config, JSON_UNESCAPED_UNICODE);
        $this->pages[$id] = new class($this, [
            'id' => $id, 'parent' => $parent, 'template' => $template, 'context_key' => $context,
            'tv_mpc_config' => $this->stored[$id],
        ]) extends ModxObjectStub {
            private SiteStub $site;

            public function __construct(SiteStub $site, array $data)
            {
                parent::__construct('modResource', $data);
                $this->site = $site;
            }

            public function setTVValue(string $tvName, $value): bool
            {
                // Как в MODX 2: отказ базы не виден ни в ответе, ни в самом объекте.
                $id = (int)$this->get('id');
                $answer = $this->site->database ? ($this->site->database)($id, $value, ++$this->site->writes) : true;
                if ($answer !== false) {
                    $this->site->stored[$id] = is_string($answer) ? $answer : $value;
                }
                return parent::setTVValue($tvName, $value);
            }

            public function checkPolicy($name): bool
            {
                $id = (int)$this->get('id');
                return !in_array($id, $name === 'save' ? $this->site->noSave : $this->site->noRead, true);
            }
        };
    }

    public function config(int $id): array
    {
        return json_decode($this->raw($id), true);
    }

    public function raw(int $id): string
    {
        return $this->stored[$id];
    }

    public function invokeEvent(string $name, array $params = []): void
    {
        if ($name === 'mpcOnFieldSave') {
            $this->saved[] = $params['address'];
        }
        parent::invokeEvent($name, $params);
    }

    public function getOption(string $key, $default = null, $defaultValue = null)
    {
        return $this->config[$key] ?? $defaultValue ?? $default;
    }

    public function getContext(string $key)
    {
        if (!isset($this->contexts[$key])) {
            return null;
        }
        return new class($key, $this->contexts[$key]) {
            public string $key;
            public array $config;
            public function __construct(string $key, array $config) { $this->key = $key; $this->config = $config; }
            public function get($name) { return $this->key; }
        };
    }

    /** @var array<string,string> подключённые пакеты xPDO => путь к модели */
    public array $packages = [];
    /** Сколько запросов очереди закрыто */
    public int $closed = 0;

    public function addPackage(string $name, string $path, ?string $tablePrefix = null): bool
    {
        $this->packages[$name] = $path;
        return true;
    }

    public function getObject(string $class, $conditions = null): ?object
    {
        if ($class === 'migxConfig') {
            // Как в xPDO: пока пакет migx не подключён, класса нет.
            if (!isset($this->packages['migx'])) {
                return null;
            }
            $tabs = $this->schemas[$conditions['name']] ?? null;
            return $tabs === null ? null : new ModxObjectStub($class, ['formtabs' => json_encode($tabs)]);
        }
        if ($class !== 'modResource') {
            return null;
        }
        if (!is_array($conditions)) {
            return $this->pages[(int)$conditions] ?? null;
        }
        foreach ($this->pages as $page) {
            if ((int)$page->get('parent') === (int)($conditions['parent'] ?? -1)
                && (int)$page->get('template') === (int)($conditions['template'] ?? -1)) {
                return $page;
            }
        }
        return null;
    }

    public function hasPermission($name): bool { return $this->permission; }

    public function getTableName($class) { return 'site_content'; }

    public function prepare($sql)
    {
        return new class($this, $sql) {
            private SiteStub $site;
            private string $sql;
            private $param;
            public function __construct(SiteStub $site, string $sql) { $this->site = $site; $this->sql = $sql; }
            public function execute(array $params): bool
            {
                $this->param = $params[0];
                if (strpos($this->sql, 'default_text') !== false) {
                    return !$this->site->readDown;
                }
                return !$this->site->lockDown || strpos($this->sql, '_LOCK(') === false;
            }
            public function closeCursor(): bool { $this->site->closed++; return true; }
            public function fetchColumn()
            {
                if (strpos($this->sql, '_LOCK(') !== false) {
                    $this->site->locks[] = $this->sql . ' ' . $this->param;
                    return $this->site->lockBusy ? '0' : '1';
                }
                if (strpos($this->sql, 'default_text') !== false) {
                    $this->site->reads++;
                    return $this->site->stored[(int)$this->param] ?? false;
                }
                $page = $this->site->pages[(int)$this->param] ?? null;
                return $page ? $page->get('context_key') : false;
            }
        };
    }
}
