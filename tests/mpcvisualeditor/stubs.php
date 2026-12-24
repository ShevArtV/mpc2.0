<?php
/** Минимальные заглушки ядра: ровно то, к чему обращаются проверяемые классы. */

class modTemplateVar
{
    public $bindings = ['FILE', 'CHUNK', 'DOCUMENT', 'RESOURCE', 'SELECT', 'EVAL', 'INHERIT', 'DIRECTORY'];
    private string $type;

    public function __construct(string $type)
    {
        $this->type = $type;
    }

    public function get($key)
    {
        return $key === 'type' ? $this->type : null;
    }

    public function parseBinding($value)
    {
        $found = [];
        return preg_match('/@(' . implode('|', $this->bindings) . ')\s*(.*)/is', trim($value), $found)
            ? [strtoupper($found[1]), trim($found[2])] : null;
    }
}

class modResource
{
    private modX $modx;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    public function checkPolicy($policy)
    {
        return in_array($policy, $this->modx->policies[$this->modx->context->get('key')], true);
    }
}

class modContext
{
    private string $key;

    public function __construct(string $key)
    {
        $this->key = $key;
    }

    public function get($field)
    {
        return $this->key;
    }
}

class modUser
{
    public function get($key)
    {
        return 0;
    }

    public function isAuthenticated($context)
    {
        return true;
    }
}

class modX
{
    public array $policies;
    public array $rights;
    public modContext $context;
    public modUser $user;

    public function __construct(array $policies, array $rights)
    {
        $this->policies = $policies;
        $this->rights = $rights;
        $this->context = new modContext('web');
        $this->user = new modUser();
    }

    public function getOption($key, $options = null, $default = null)
    {
        return $default;
    }

    public function getContext($key)
    {
        return new modContext($key);
    }

    public function hasPermission($permission)
    {
        return in_array($permission, $this->rights[$this->context->get('key')] ?? [], true);
    }

    /** Как в ядре: без load объект не отдаётся. */
    public function getObject($class, $id = null)
    {
        $resource = new modResource($this);
        return $resource->checkPolicy('load') ? $resource : null;
    }

    public function getTableName($class)
    {
        return 't';
    }

    public function prepare($sql)
    {
        return new class {
            public function execute($params)
            {
                return true;
            }

            public function fetchColumn()
            {
                return 'web';
            }
        };
    }
}
