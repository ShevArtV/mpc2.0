<?php

namespace MpcTests\Stubs;

/** MODX для проверки резолверов: таблицы в sqlite, объекты — строки таблиц. */
class ResolverModx
{
    private const TABLES = [
        'modresource'            => 'class_key, alias, context_key, parent, template, content, pagetitle, uri',
        'modsystemsetting'       => 'key, value, namespace, area, xtype',
        'modtemplate'            => 'templatename, content, category, static, static_file',
        'modtemplatevar'         => 'name, category, static, static_file, default_text',
        'modtemplatevartemplate' => 'tmplvarid, templateid',
        'mpctypedata'            => 'note',
        'modplugin'              => 'name, disabled, static, static_file, plugincode',
        'modpluginevent'         => 'pluginid, event, priority, propertyset',
        'modevent'               => 'name, groupname',
    ];

    public \PDO $db;
    /** @var string[] */
    public array $log = [];
    public array $refreshed = [];
    public array $options = [];

    public function __construct()
    {
        if (!class_exists('xPDOTransport')) {
            eval('class xPDOTransport { const PACKAGE_ACTION = "a"; const ACTION_INSTALL = 0; const ACTION_UPGRADE = 1; const ACTION_UNINSTALL = 2; }');
        }
        if (!class_exists('xPDO')) {
            eval('class xPDO { const LOG_LEVEL_ERROR = 1; const LOG_LEVEL_INFO = 3; }');
        }
        $this->db = new \PDO('sqlite::memory:');
        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        foreach (self::TABLES as $table => $columns) {
            $this->db->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, $columns)");
        }
    }

    /** @return mixed результат резолвера */
    public function resolve(string $file, int $action, array $options = [], ?object $transport = null)
    {
        $transport       = $transport ?: new \stdClass();
        $transport->xpdo = $this;
        $options[\xPDOTransport::PACKAGE_ACTION] = $action;
        return include $file;
    }

    public function insert(string $class, array $row): int
    {
        $this->newObject($class, $row)->save();
        return (int)$this->db->lastInsertId();
    }

    public function rows(string $class, string $columns): array
    {
        return $this->db->query("SELECT $columns FROM " . $this->getTableName($class) . ' ORDER BY id')->fetchAll(\PDO::FETCH_NUM);
    }

    public function getTableName(string $class): string
    {
        $name = strtolower(substr((string)strrchr('\\' . $class, '\\'), 1));
        return in_array($name, ['moddocument', 'mpctype', 'mpctypecollection'], true) ? 'modresource' : $name;
    }

    public function newObject(string $class, array $row = []): ResolverRow
    {
        $table = $this->getTableName($class);
        if ($table === 'modresource' && $class !== 'modResource') {
            $row += ['class_key' => $class];
        } elseif ($table === 'modresource') {
            $row += ['class_key' => 'modDocument'];
        }
        return new ResolverRow($this->db, $table, $row, array_map('trim', explode(',', self::TABLES[$table])));
    }

    /** @return ResolverRow[] */
    public function getCollection(string $class, array $criteria = []): array
    {
        $table = $this->getTableName($class);
        if (!isset(self::TABLES[$table])) {
            return [];
        }
        $where = $values = [];
        foreach ($criteria as $field => $value) {
            [$field, $operator] = explode(':', $field . ':=');
            $where[] = $operator === 'IN' ? $field . ' IN (' . implode(',', array_fill(0, count($value), '?')) . ')' : "$field $operator ?";
            array_push($values, ...(array)$value);
        }
        $rows = $this->db->prepare("SELECT * FROM $table" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id');
        $rows->execute($values);
        return array_map(function (array $row) use ($class): ResolverRow {
            return $this->newObject($class, $row);
        }, $rows->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function getIterator(string $class, array $criteria = []): array
    {
        return $this->getCollection($class, $criteria);
    }

    public function getObject(string $class, $criteria): ?ResolverRow
    {
        $criteria = is_array($criteria) ? $criteria : [$class === 'modSystemSetting' ? 'key' : 'id' => $criteria];
        return $this->getCollection($class, $criteria)[0] ?? null;
    }

    public function getCount(string $class, array $criteria = []): int
    {
        return count($this->getCollection($class, $criteria));
    }

    /** Единственный запрос резолверов через newQuery — имена и ID полей TV. */
    public function newQuery(string $class): object
    {
        $query = new class {
            public $stmt;
            public function select(...$args): void {}
            public function where(...$args): void {}
            public function prepare(): void {}
        };
        $query->stmt = $this->db->prepare('SELECT name, id FROM ' . $this->getTableName($class));
        return $query;
    }

    public function prepare(string $sql)
    {
        return $this->db->prepare($sql);
    }

    public function getOption(string $key, $options = null, $default = null)
    {
        $setting = $this->getObject('modSystemSetting', $key);
        return $this->options[$key] ?? ($setting ? $setting->get('value') : $default);
    }

    public function log($level, $text, ...$args): void
    {
        $this->log[] = ($level === 1 ? 'ERROR ' : '') . $text;
    }

    public function setLogLevel($level): int
    {
        return 1;
    }

    public function getLogTarget(): string
    {
        return 'FILE';
    }

    public function getCacheManager(): self
    {
        return $this;
    }

    public function refresh(array $providers): void
    {
        $this->refreshed += $providers;
    }

    public function addPackage(...$args): bool
    {
        return true;
    }

    public function getManager(): self
    {
        return $this;
    }

    public function createObjectContainer(string $class): bool
    {
        return true;
    }
}
