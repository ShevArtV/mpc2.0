<?php

class modExtraPackage
{
    /** @var modX $modx */
    public $modx;
    /** @var array $config */
    public $config = [];

    /** @var modPackageBuilder $builder */
    public $builder;
    /** @var modCategory $vehicle */
    public $category;
    public $category_attributes = [];

    protected $_idx = 1;


    /**
     * modExtraPackage constructor.
     *
     * @param $core_path
     * @param array $config
     */
    public function __construct($core_path, array $config = [])
    {
        /** @noinspection PhpIncludeInspection */
        require($core_path . 'model/modx/modx.class.php');
        /** @var modX $modx */
        $this->modx = new modX();
        $this->modx->initialize('mgr');
        $this->modx->getService('error', 'error.modError');

        $root = dirname(dirname(__FILE__)) . '/';
        $assets = $root . 'assets/components/' . $config['name_lower'] . '/';
        $core = $root . 'core/components/' . $config['name_lower'] . '/';

        $this->config = array_merge([
            'log_level' => modX::LOG_LEVEL_INFO,
            'log_target' => XPDO_CLI_MODE ? 'ECHO' : 'HTML',

            'root' => $root,
            'build' => $root . '_build/',
            'elements' => $root . '_build/elements/',
            'resolvers' => $root . '_build/resolvers/',

            'assets' => $assets,
            'core' => $core,
        ], $config);
        $this->modx->setLogLevel($this->config['log_level']);
        $this->modx->setLogTarget($this->config['log_target']);

        $this->initialize();
    }


    /**
     * Initialize package builder
     */
    protected function initialize()
    {
        $this->builder = $this->modx->getService('transport.modPackageBuilder');
        $this->builder->createPackage($this->config['name_lower'], $this->config['version'], $this->config['release']);
        $this->builder->registerNamespace($this->config['name_lower'], false, true, '{core_path}components/' . $this->config['name_lower'] . '/');
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Created Transport Package and Namespace.');

        $this->category = $this->modx->newObject('modCategory');
        $this->category->set('category', $this->config['name']);
        $this->category_attributes = [
            xPDOTransport::UNIQUE_KEY => 'category',
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UPDATE_OBJECT => true,
            xPDOTransport::RELATED_OBJECTS => true,
            xPDOTransport::RELATED_OBJECT_ATTRIBUTES => [],
        ];
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Created main Category.');
    }


    /**
     * Update the model
     */
    protected function model()
    {
        $model_file = $this->config['core'] . 'model/schema/' . $this->config['name_lower'] . '.mysql.schema.xml';
        if (!file_exists($model_file) || empty(file_get_contents($model_file))) {
            return;
        }
        /** @var xPDOCacheManager $cache */
        if ($cache = $this->modx->getCacheManager()) {
            $cache->deleteTree(
                $this->config['core'] . 'model/' . $this->config['name_lower'] . '/mysql',
                ['deleteTop' => true, 'skipDirs' => false, 'extensions' => []]
            );
        }

        /** @var xPDOManager $manager */
        $manager = $this->modx->getManager();
        /** @var xPDOGenerator $generator */
        $generator = $manager->getGenerator();
        $generator->parseSchema(
            $this->config['core'] . 'model/schema/' . $this->config['name_lower'] . '.mysql.schema.xml',
            $this->config['core'] . 'model/'
        );
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Model updated');
    }


    /**
     * Install nodejs and update assets
     */
    protected function assets()
    {
        $output = [];
        if (!file_exists($this->config['build'] . 'node_modules')) {
            putenv('PATH=' . trim(shell_exec('echo $PATH')) . ':' . dirname(MODX_BASE_PATH) . '/');
            if (file_exists($this->config['build'] . 'package.json')) {
                $this->modx->log(modX::LOG_LEVEL_INFO, 'Trying to install or update nodejs dependencies');
                $output = [
                    shell_exec('cd ' . $this->config['build'] . ' && npm config set scripts-prepend-node-path true && npm install'),
                ];
            }
            if (file_exists($this->config['build'] . 'gulpfile.js')) {
                $output = array_merge($output, [
                    shell_exec('cd ' . $this->config['build'] . ' && npm link gulp'),
                    shell_exec('cd ' . $this->config['build'] . ' && gulp copy'),
                ]);
            }
            if ($output) {
                $this->modx->log(xPDO::LOG_LEVEL_INFO, implode("\n", array_map('trim', $output)));
            }
        }
        if (file_exists($this->config['build'] . 'gulpfile.js')) {
            $output = shell_exec('cd ' . $this->config['build'] . ' && gulp default 2>&1');
            $this->modx->log(xPDO::LOG_LEVEL_INFO, 'Compile scripts and styles ' . trim($output));
        }
    }


    /**
     * Add settings
     */
    protected function settings()
    {
        /** @noinspection PhpIncludeInspection */
        $settings = include($this->config['elements'] . 'settings.php');
        if (!is_array($settings)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in System Settings');

            return;
        }
        $attributes = [
            xPDOTransport::UNIQUE_KEY => 'key',
            xPDOTransport::PRESERVE_KEYS => true,
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['settings']),
            xPDOTransport::RELATED_OBJECTS => false,
        ];
        foreach ($settings as $name => $data) {
            /** @var modSystemSetting $setting */
            $setting = $this->modx->newObject('modSystemSetting');
            $setting->fromArray(array_merge([
                'key' => $name,
                'namespace' => $this->config['name_lower'],
            ], $data), '', true, true);
            $vehicle = $this->builder->createVehicle($setting, $attributes);
            $this->builder->putVehicle($vehicle);
        }
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($settings) . ' System Settings');
    }


    /**
     * Add menus
     */
    protected function menus()
    {
        /** @noinspection PhpIncludeInspection */
        $menus = include($this->config['elements'] . 'menus.php');
        if (!is_array($menus)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in Menus');

            return;
        }
        $attributes = [
            xPDOTransport::PRESERVE_KEYS => true,
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['menus']),
            xPDOTransport::UNIQUE_KEY => 'text',
            xPDOTransport::RELATED_OBJECTS => true,
        ];
        if (is_array($menus)) {
            foreach ($menus as $name => $data) {
                /** @var modMenu $menu */
                $menu = $this->modx->newObject('modMenu');
                $menu->fromArray(array_merge([
                    'text' => $name,
                    'parent' => 'components',
                    'namespace' => $this->config['name_lower'],
                    'icon' => '',
                    'menuindex' => 0,
                    'params' => '',
                    'handler' => '',
                ], $data), '', true, true);
                $vehicle = $this->builder->createVehicle($menu, $attributes);
                $this->builder->putVehicle($vehicle);
            }
        }
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($menus) . ' Menus');
    }


    /**
     * Add Dashboard Widgets
     */
    protected function widgets()
    {
        /** @noinspection PhpIncludeInspection */
        $widgets = include($this->config['elements'] . 'widgets.php');
        if (!is_array($widgets)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in Dashboard Widgets');

            return;
        }
        $attributes = [
            xPDOTransport::PRESERVE_KEYS => true,
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['widgets']),
            xPDOTransport::UNIQUE_KEY => 'name',
        ];
        foreach ($widgets as $name => $data) {
            /** @var modDashboardWidget $widget */
            $widget = $this->modx->newObject('modDashboardWidget');
            $widget->fromArray(array_merge([
                'name' => $name,
                'namespace' => 'core',
                'lexicon' => 'core:dashboards',
            ], $data), '', true, true);
            $vehicle = $this->builder->createVehicle($widget, $attributes);
            $this->builder->putVehicle($vehicle);
        }
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($widgets) . ' Dashboard Widgets');
    }


    /**
     * Add resources
     */
    protected function resources()
    {
        /** @noinspection PhpIncludeInspection */
        $resources = include($this->config['elements'] . 'resources.php');
        if (!is_array($resources)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in Resources');

            return;
        }
        $attributes = [
            xPDOTransport::UNIQUE_KEY => 'alias',
            xPDOTransport::PRESERVE_KEYS => true,
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['resources']),
            xPDOTransport::RELATED_OBJECTS => false,
        ];
        $objects = [];
        foreach ($resources as $context => $items) {
            $menuindex = 0;
            foreach ($items as $alias => $item) {
                $item['alias'] = $alias;
                $item['context_key'] = $context;
                $item['menuindex'] = $menuindex++;
                $objects = array_merge(
                    $objects,
                    $this->_addResource($item, $alias)
                );
            }
        }

        /** @var modResource $resource */
        foreach ($objects as $resource) {
            $vehicle = $this->builder->createVehicle($resource, $attributes);
            $this->builder->putVehicle($vehicle);
        }
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($objects) . ' Resources');
    }


    /**
     * Add plugins
     */
    protected function plugins()
    {
        /** @noinspection PhpIncludeInspection */
        $plugins = include($this->config['elements'] . 'plugins.php');
        if (!is_array($plugins)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in Plugins');

            return;
        }
        $this->category_attributes[xPDOTransport::RELATED_OBJECT_ATTRIBUTES]['Plugins'] = [
            xPDOTransport::UNIQUE_KEY => 'name',
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['plugins']),
            xPDOTransport::RELATED_OBJECTS => true,
            xPDOTransport::RELATED_OBJECT_ATTRIBUTES => [
                'PluginEvents' => [
                    xPDOTransport::PRESERVE_KEYS => true,
                    // Приоритет существующего события — настройка сайта.
                    xPDOTransport::UPDATE_OBJECT => false,
                    xPDOTransport::UNIQUE_KEY => ['pluginid', 'event'],
                ],
            ],
        ];
        $objects = [];
        foreach ($plugins as $name => $data) {
            /** @var modPlugin $plugin */
            $plugin = $this->modx->newObject('modPlugin');
            $plugin->fromArray(array_merge([
                'name' => $name,
                'category' => 0,
                'description' => @$data['description'],
                'plugincode' => $this::_getContent($this->config['core'] . 'elements/plugins/' . $data['file'] . '.php'),
                'static' => !empty($this->config['static']['plugins']),
                'source' => 1,
                'static_file' => 'core/components/' . $this->config['name_lower'] . '/elements/plugins/' . $data['file'] . '.php',
            ], $data), '', true, true);

            $events = [];
            if (!empty($data['events'])) {
                foreach ($data['events'] as $event_name => $event_data) {
                    /** @var modPluginEvent $event */
                    $event = $this->modx->newObject('modPluginEvent');
                    $event->fromArray(array_merge([
                        'event' => $event_name,
                        'priority' => 0,
                        'propertyset' => 0,
                    ], $event_data), '', true, true);
                    $events[] = $event;
                }
            }
            if (!empty($events)) {
                $plugin->addMany($events);
            }
            $objects[] = $plugin;
        }
        $this->category->addMany($objects);
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($objects) . ' Plugins');
    }


    /**
     * Add snippets
     */
    protected function snippets()
    {
        /** @noinspection PhpIncludeInspection */
        $snippets = include($this->config['elements'] . 'snippets.php');
        if (!is_array($snippets)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in Snippets');

            return;
        }
        $this->category_attributes[xPDOTransport::RELATED_OBJECT_ATTRIBUTES]['Snippets'] = [
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['snippets']),
            xPDOTransport::UNIQUE_KEY => 'name',
        ];
        $objects = [];
        foreach ($snippets as $name => $data) {
            /** @var modSnippet[] $objects */
            $objects[$name] = $this->modx->newObject('modSnippet');
            $objects[$name]->fromArray(array_merge([
                'id' => 0,
                'name' => $name,
                'description' => @$data['description'],
                'snippet' => $this::_getContent($this->config['core'] . 'elements/snippets/' . $data['file'] . '.php'),
                'static' => !empty($this->config['static']['snippets']),
                'source' => 1,
                'static_file' => 'core/components/' . $this->config['name_lower'] . '/elements/snippets/' . $data['file'] . '.php',
            ], $data), '', true, true);
            $properties = [];
            foreach (@$data['properties'] as $k => $v) {
                $properties[] = array_merge([
                    'name' => $k,
                    'desc' => $this->config['name_lower'] . '_prop_' . $k,
                    'lexicon' => $this->config['name_lower'] . ':properties',
                ], $v);
            }
            $objects[$name]->setProperties($properties);
        }
        $this->category->addMany($objects);
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($objects) . ' Snippets');
    }


    /**
     * Add chunks
     */
    protected function chunks()
    {
        /** @noinspection PhpIncludeInspection */
        $chunks = include($this->config['elements'] . 'chunks.php');
        if (!is_array($chunks)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in Chunks');

            return;
        }
        $this->category_attributes[xPDOTransport::RELATED_OBJECT_ATTRIBUTES]['Chunks'] = [
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['chunks']),
            xPDOTransport::UNIQUE_KEY => 'name',
        ];
        $objects = [];
        foreach ($chunks as $name => $data) {
            /** @var modChunk[] $objects */
            $objects[$name] = $this->modx->newObject('modChunk');
            $objects[$name]->fromArray(array_merge([
                'id' => 0,
                'name' => $name,
                'description' => @$data['description'],
                'snippet' => $this::_getContent($this->config['core'] . 'elements/chunks/' . $data['file'] . '.tpl'),
                'static' => !empty($this->config['static']['chunks']),
                'source' => 1,
                'static_file' => 'core/components/' . $this->config['name_lower'] . '/elements/chunks/' . $data['file'] . '.tpl',
            ], $data), '', true, true);
            $objects[$name]->setProperties(@$data['properties']);
        }
        $this->category->addMany($objects);
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($objects) . ' Chunks');
    }


    /**
     * Add templates
     */
    protected function templates()
    {
        /** @noinspection PhpIncludeInspection */
        $templates = include($this->config['elements'] . 'templates.php');
        if (!is_array($templates)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in Templates');

            return;
        }
        $this->category_attributes[xPDOTransport::RELATED_OBJECT_ATTRIBUTES]['Templates'] = [
            xPDOTransport::UNIQUE_KEY => 'templatename',
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['templates']),
            xPDOTransport::RELATED_OBJECTS => false,
        ];
        $objects = [];
        foreach ($templates as $name => $data) {
            /** @var modTemplate[] $objects */
            $objects[$name] = $this->modx->newObject('modTemplate');
            $objects[$name]->fromArray(array_merge([
                'templatename' => $name,
                'description' => $data['description'],
                'content' => $this::_getContent($this->config['core'] . 'elements/templates/' . $data['file'] . '.tpl'),
                'static' => !empty($this->config['static']['templates']),
                'source' => 1,
                'static_file' => 'core/components/' . $this->config['name_lower'] . '/elements/templates/' . $data['file'] . '.tpl',
            ], $data), '', true, true);
        }
        $this->category->addMany($objects);
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($objects) . ' Templates');
    }

    /**
     * Add access policy
     */
    protected function policies()
    {
        /** @noinspection PhpIncludeInspection */
        $policies = include($this->config['elements'] . 'policies.php');
        if (!is_array($policies)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in Access Policies');
            return;
        }
        $attributes = [
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UNIQUE_KEY => array('name'),
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['policies']),
        ];
        foreach ($policies as $name => $data) {
            if (isset($data['data'])) {
                $data['data'] = json_encode($data['data']);
            }
            /** @var $policy modAccessPolicy */
            $policy = $this->modx->newObject('modAccessPolicy');
            $policy->fromArray(array_merge(array(
                    'name' => $name,
                    'lexicon' => $this->config['name_lower'] . ':permissions',
                ), $data)
                , '', true, true);
            $vehicle = $this->builder->createVehicle($policy, $attributes);
            $this->builder->putVehicle($vehicle);
        }
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($policies) . ' Access Policies');
    }


    /**
     * Add policy templates
     */
    protected function policy_templates()
    {
        /** @noinspection PhpIncludeInspection */
        $policy_templates = include($this->config['elements'] . 'policy_templates.php');
        if (!is_array($policy_templates)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in Policy Templates');
            return;
        }
        $attributes = [
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UNIQUE_KEY => array('name'),
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['policy_templates']),
            xPDOTransport::RELATED_OBJECTS => true,
            xPDOTransport::RELATED_OBJECT_ATTRIBUTES => array(
                'Permissions' => array(
                    xPDOTransport::PRESERVE_KEYS => false,
                    xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['permission']),
                    xPDOTransport::UNIQUE_KEY => array('template', 'name'),
                ),
            ),
        ];
        foreach ($policy_templates as $name => $data) {
            $permissions = array();
            if (isset($data['permissions']) && is_array($data['permissions'])) {
                foreach ($data['permissions'] as $name2 => $data2) {
                    /** @var $permission modAccessPermission */
                    $permission = $this->modx->newObject('modAccessPermission');
                    $permission->fromArray(array_merge(array(
                            'name' => $name2,
                            'description' => $name2,
                            'value' => true,
                        ), $data2)
                        , '', true, true);
                    $permissions[] = $permission;
                }
            }
            /** @var $permission modAccessPolicyTemplate */
            $permission = $this->modx->newObject('modAccessPolicyTemplate');
            $permission->fromArray(array_merge(array(
                    'name' => $name,
                    'lexicon' => $this->config['name_lower'] . ':permissions',
                ), $data)
                , '', true, true);
            if (!empty($permissions)) {
                $permission->addMany($permissions);
            }
            $vehicle = $this->builder->createVehicle($permission, $attributes);
            $this->builder->putVehicle($vehicle);
        }
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($policy_templates) . ' Access Policy Templates');
    }


    /**
     * @param $filename
     *
     * @return string
     */
    static public function _getContent($filename)
    {
        if (file_exists($filename)) {
            $file = trim(file_get_contents($filename));

            return preg_match('#\<\?php(.*)#is', $file, $data)
                ? rtrim(rtrim(trim(@$data[1]), '?>'))
                : $file;
        }

        return '';
    }


    /**
     * @param array $data
     * @param string $uri
     * @param int $parent
     *
     * @return array
     */
    protected function _addResource(array $data, $uri, $parent = 0)
    {
        $file = $data['context_key'] . '/' . $uri;
        /** @var modResource $resource */
        $resource = $this->modx->newObject('modResource');
        $resource->fromArray(array_merge([
            'parent' => $parent,
            'published' => true,
            'deleted' => false,
            'hidemenu' => false,
            'createdon' => time(),
            'template' => 1,
            'isfolder' => !empty($data['isfolder']) || !empty($data['resources']),
            'uri' => $uri,
            'uri_override' => false,
            'richtext' => false,
            'searchable' => true,
            'content' => $this::_getContent($this->config['core'] . 'elements/resources/' . $file . '.tpl'),
        ], $data), '', true, true);

        if (!empty($data['groups'])) {
            foreach ($data['groups'] as $group) {
                $resource->joinGroup($group);
            }
        }
        $resources[] = $resource;

        if (!empty($data['resources'])) {
            $menuindex = 0;
            foreach ($data['resources'] as $alias => $item) {
                if (!isset($item['id'])) {
                    $item['id'] = $this->_idx++;
                }
                $item['alias'] = $alias;
                $item['context_key'] = $data['context_key'];
                $item['menuindex'] = $menuindex++;
                $resources = array_merge(
                    $resources,
                    $this->_addResource($item, $uri . '/' . $alias, $data['id'])
                );
            }
        }

        return $resources;
    }


    /**
     *  Install package
     */
    protected function install()
    {
        $signature = $this->builder->getSignature();
        $sig = explode('-', $signature);
        $versionSignature = explode('.', $sig[1]);

        /** @var modTransportPackage $package */
        if (!$package = $this->modx->getObject('transport.modTransportPackage', ['signature' => $signature])) {
            $package = $this->modx->newObject('transport.modTransportPackage');
            $package->set('signature', $signature);
            $package->fromArray([
                'created' => date('Y-m-d h:i:s'),
                'updated' => null,
                'state' => 1,
                'workspace' => 1,
                'provider' => 0,
                'source' => $signature . '.transport.zip',
                'package_name' => $this->config['name'],
                'version_major' => $versionSignature[0],
                'version_minor' => !empty($versionSignature[1]) ? $versionSignature[1] : 0,
                'version_patch' => !empty($versionSignature[2]) ? $versionSignature[2] : 0,
            ]);
            if (!empty($sig[2])) {
                $r = preg_split('#([0-9]+)#', $sig[2], -1, PREG_SPLIT_DELIM_CAPTURE);
                if (is_array($r) && !empty($r)) {
                    $package->set('release', $r[0]);
                    $package->set('release_index', (isset($r[1]) ? $r[1] : '0'));
                } else {
                    $package->set('release', $sig[2]);
                }
            }
            $package->save();
        }
        if ($package->install()) {
            $this->modx->runProcessor('system/clearcache');
        }
    }

    protected function events(){
        /** @noinspection PhpIncludeInspection */
        $events = include($this->config['elements'] . 'events.php');
        if(empty($events)){ // была опечатка $vents → гард не срабатывал; пропускаем, если событий нет
            return;
        }
        $attributes = [
            xPDOTransport::PRESERVE_KEYS => true,
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['events']),
        ];
        foreach($events as $name => $data){
            $event = $this->modx->newObject('modEvent');
            $event->fromArray([
                'name' => $name,
                'service' => 6,
                'groupname' => PKG_NAME,
            ], '', true, true);
            $vehicle = $this->builder->createVehicle($event, $attributes);
            $this->builder->putVehicle($vehicle);
        }
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($events) . ' System Events');
    }


    /**
     * @return modPackageBuilder
     */
    /**
     * Копия vendor только с рантайм-зависимостями: в архив он входит одним каталогом.
     */
    private function runtimeVendor(string $source, array $keep): string
    {
        $temp   = sys_get_temp_dir() . '/' . uniqid('mpc-build-', true);
        $target = $temp . '/vendor';
        $cache  = $this->modx->getCacheManager();
        register_shutdown_function(static function () use ($cache, $temp) {
            $cache->deleteTree($temp, ['deleteTop' => true, 'skipDirs' => false, 'extensions' => []]);
        });
        if (!mkdir($target, 0755, true)) {
            throw new RuntimeException('Сборка остановлена: не создан каталог ' . $target);
        }
        foreach ($keep as $item) {
            $path = $source . '/' . $item;
            $done = is_dir($path) ? $cache->copyTree($path, $target . '/' . $item) : copy($path, $target . '/' . $item);
            if (!$done) {
                throw new RuntimeException('Сборка остановлена: не скопирован ' . $path);
            }
        }
        return $target;
    }

    /**
     * Гарантирует, что services/vendor/composer/*-autoload не ссылается на
     * dev-зависимости, которые не попадают в transport-пакет. Предпочтительно
     * перегенерировать autoload через composer без dev; если composer недоступен
     * на сборочном сервере — детерминированно вычищаем dev-записи из files-autoload.
     *
     * @param string $servicesDir абсолютный путь к каталогу services/
     */
    protected function prepareVendorProdAutoload($servicesDir)
    {
        $composerDir = $servicesDir . '/vendor/composer';
        if (!is_dir($composerDir)) {
            return;
        }

        // 1) Честная перегенерация боевого autoload (чистит files + classmap + static).
        $regenerated = false;
        if (function_exists('exec') && is_file($servicesDir . '/composer.json')) {
            $out = [];
            $code = 1;
            @exec('cd ' . escapeshellarg($servicesDir)
                . ' && composer dump-autoload --no-dev --optimize --no-interaction 2>&1', $out, $code);
            if ($code === 0) {
                $regenerated = true;
                $this->modx->log(modX::LOG_LEVEL_INFO, '[build] vendor autoload перегенерирован без dev (composer)');
                // Вернуть dev-autoload после сборки, чтобы не ломать локальные тесты.
                register_shutdown_function(static function () use ($servicesDir) {
                    @exec('cd ' . escapeshellarg($servicesDir)
                        . ' && composer dump-autoload --optimize --no-interaction 2>&1');
                });
            }
        }

        // 2) Fallback/страховка: если composer недоступен — вручную опустошаем
        //    files-autoload (единственное, что грузится eagerly; classmap/psr-4
        //    на dev-классы ленивы и в проде безвредны).
        if (!$regenerated) {
            $filesPhp = $composerDir . '/autoload_files.php';
            if (is_file($filesPhp)) {
                file_put_contents($filesPhp,
                    "<?php\n\n// autoload_files.php @generated by Composer\n\n"
                    . "\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\n"
                    . "return array();\n");
            }
            $staticPhp = $composerDir . '/autoload_static.php';
            if (is_file($staticPhp)) {
                $src = file_get_contents($staticPhp);
                $src = preg_replace(
                    '/(public\s+static\s+\$files\s*=\s*array\s*\()[^;]*?(\);)/s',
                    "$1\n    $2",
                    $src, 1);
                file_put_contents($staticPhp, $src);
            }
            $this->modx->log(modX::LOG_LEVEL_INFO, '[build] vendor files-autoload вычищен от dev (fallback)');
        }
    }


    public function process()
    {
        $this->model();
        $this->assets();

        // Add elements
        $elements = scandir($this->config['elements']);
        foreach ($elements as $element) {
            if (in_array($element[0], ['_', '.'])) {
                continue;
            }
            $name = preg_replace('#\.php$#', '', $element);
            if (method_exists($this, $name)) {
                $this->{$name}();
            }
        }

        // Create main vehicle
        /** @var modTransportVehicle $vehicle */
        $vehicle = $this->builder->createVehicle($this->category, $this->category_attributes);

        // Привести services/vendor к боевому виду ДО упаковки: composer-генератор
        // прописывает в files-autoload dev-зависимости (myclabs/deep-copy,
        // phpunit/.../Functions.php), а $vendorKeep ниже физически выкидывает их из
        // пакета. files-autoload грузится eagerly при vendor/autoload.php → require
        // несуществующего файла → Fatal, кладёт сайт при установке (инцидент 2026-06-16).
        $this->prepareVendorProdAutoload(rtrim($this->config['core'], '/\\') . '/services');

        // Files resolvers.
        // Папку компонента пакуем НЕ целиком, а поэлементно, чтобы исключить из
        // services/ сборочный мусор (composer.phar ~2.6 МБ, tests/, logs/,
        // .phpunit.result.cache) и dev-зависимости vendor (PHPUnit и его пакеты).
        // В рантайме из vendor нужны только didom + openspout + автозагрузчик
        // (см. require в services/composer.json) — иначе transport-пакет раздувается
        // до мегабайт. Аналогично исключению assets/media ниже.
        $name        = $this->config['name_lower'];
        $coreDir     = rtrim($this->config['core'], '/\\');
        $coreTarget  = "return MODX_CORE_PATH . 'components/" . $name . "/';";
        // Что не должно попадать в пакет из services/
        $servicesSkip = ['composer.phar', '.phpunit.result.cache', 'phpunit.xml',
            'phpunit.xml.dist', 'tests', 'logs', 'composer.json', 'composer.lock'];
        // vendor: оставляем только рантайм-зависимости, остальное (dev) выкидываем
        $vendorKeep = ['composer', 'autoload.php', 'imangazaliev', 'openspout'];

        // Удаление: файлы сайта сохраняются до того, как файловые резолверы ниже сотрут каталог
        if (is_file($this->config['resolvers'] . '0auninstall.php')) { // у mpcVisualEditor его нет
            $vehicle->resolve('php', ['source' => $this->config['resolvers'] . '0auninstall.php']);
        }

        foreach (scandir($coreDir) as $item) {
            if (in_array($item, ['.', '..'], true)) {
                continue;
            }
            $path = $coreDir . '/' . $item;
            if ($item === 'services' && is_dir($path)) {
                $servicesTarget = "return MODX_CORE_PATH . 'components/" . $name . "/services/';";
                foreach (scandir($path) as $sItem) {
                    if (in_array($sItem, ['.', '..'], true) || in_array($sItem, $servicesSkip, true)) {
                        continue;
                    }
                    $sPath = $path . '/' . $sItem;
                    if ($sItem === 'vendor' && is_dir($sPath)) {
                        $vehicle->resolve('file', [
                            'source' => $this->runtimeVendor($sPath, $vendorKeep),
                            'target' => $servicesTarget,
                        ]);
                        continue;
                    }
                    $vehicle->resolve('file', [
                        'source' => $sPath,
                        'target' => $servicesTarget,
                    ]);
                }
                continue;
            }
            if ($item === 'lexicon' && is_dir($path)) {
                // Пакуем ТОЛЬКО UI-лексикон default.inc.php по языкам. Контент-
                // лексиконы (имена по идентификатору ресурса: contacts/page-types/
                // <id>/...) — пер-сайтовые артефакты грабера, в дистрибутив не
                // входят: иначе в пакет утекают демо-переводы сборочного стенда,
                // которые грузятся на КАЖДОЙ странице (contacts + static-blocks).
                foreach (scandir($path) as $lang) {
                    if (in_array($lang, ['.', '..'], true)) {
                        continue;
                    }
                    $langPath    = $path . '/' . $lang;
                    $defaultFile = $langPath . '/default.inc.php';
                    if (is_dir($langPath) && is_file($defaultFile)) {
                        $vehicle->resolve('file', [
                            'source' => $defaultFile,
                            'target' => "return MODX_CORE_PATH . 'components/" . $name . "/lexicon/" . $lang . "/';",
                        ]);
                    }
                }
                continue;
            }
            $vehicle->resolve('file', [
                'source' => $path,
                'target' => $coreTarget,
            ]);
        }
        // Ассеты пакуем поэлементно, ИСКЛЮЧАЯ runtime-папку media/: туда
        // MediaDownloader скачивает медиа-контент сайта (rfield/tv + поля),
        // в транспорт-пакет он не нужен и раздувает его.
        $assetsDir = rtrim($this->config['assets'], '/\\');
        foreach (scandir($assetsDir) as $item) {
            if (in_array($item, ['.', '..', 'media'], true)) {
                continue;
            }
            $vehicle->resolve('file', [
                'source' => $assetsDir . '/' . $item,
                'target' => "return MODX_ASSETS_PATH . 'components/" . $this->config['name_lower'] . "/';",
            ]);
        }

        // Add resolvers into vehicle
        $resolvers = scandir($this->config['resolvers']);

        foreach ($resolvers as $resolver) {
            if (in_array($resolver[0], ['_', '.']) || $resolver === '0auninstall.php') { // уже первым
                continue;
            }
            if ($vehicle->resolve('php', ['source' => $this->config['resolvers'] . $resolver])) {
                $this->modx->log(modX::LOG_LEVEL_INFO, 'Added resolver ' . preg_replace('#\.php$#', '', $resolver));
            }
        }
        $this->builder->putVehicle($vehicle);

        // Ядро MODX держит modx_transport_packages.attributes в utf8 (3 байта),
        // а в changelog есть эмодзи (4-байтные символы) → UPDATE падает с
        // SQLSTATE 22007 / «Incorrect string value». Вырезаем 4-байтные символы
        // на сборке, исходные доки не трогаем.
        $strip4byte = static function ($text) {
            return preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', (string)$text);
        };
        $attributes = [
            'changelog' => $strip4byte(file_get_contents($this->config['core'] . 'docs/changelog.txt')),
            'license' => $strip4byte(file_get_contents($this->config['core'] . 'docs/license.txt')),
            'readme' => $strip4byte(file_get_contents($this->config['core'] . 'docs/readme.txt')),
        ];
        // Модалка параметров при установке — только если у пакета есть форма
        // (_build[/<pkg>]/setup.options.php). Значения сабмитятся в $options
        // резолверов → resolvers/Asetupoptions.php. У mpcVE формы нет.
        $setupOptions = $this->config['build'] . 'setup.options.php';
        if (file_exists($setupOptions)) {
            $attributes['setup-options'] = ['source' => $setupOptions];
        }
        $this->builder->setPackageAttributes($attributes);
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Added package attributes' . (isset($attributes['setup-options']) ? ' and setup options.' : '.'));

        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packing up transport package zip...');
        $this->builder->pack();

        if (!empty($this->config['install'])) {
            $this->install();
        }

        return $this->builder;
    }

}

/**
 * Выбор пакета для сборки. На одном dev-сайте живут два пакета (mpc и
 * mpcVisualEditor), у каждого свой build-конфиг под `_build/<pkg>/config.inc.php`.
 *
 *   php build.php                    → mpc        (_build/config.inc.php — дефолт, как было)
 *   php build.php mpcvisualeditor    → mpcVE       (_build/mpcvisualeditor/config.inc.php)
 *   MPC_BUILD_PKG=mpcvisualeditor php build.php
 *   build.php?pkg=mpcvisualeditor&download=1   (через коннектор/браузер)
 *
 * Каждый config.inc.php сам определяет MODX_CORE_PATH (walk-up) и при
 * необходимости переопределяет `elements`/`resolvers`/`build` на свой подкаталог.
 */
$buildTarget = '';
if (!empty($argv[1]) && $argv[1][0] !== '-') {
    $buildTarget = $argv[1];
} elseif (!empty($_REQUEST['pkg'])) {
    $buildTarget = $_REQUEST['pkg'];
} elseif (getenv('MPC_BUILD_PKG')) {
    $buildTarget = getenv('MPC_BUILD_PKG');
}
$buildTarget = preg_replace('#[^a-z0-9_]#i', '', (string)$buildTarget);

$configFile = $buildTarget
    ? dirname(__FILE__) . '/' . $buildTarget . '/config.inc.php'
    : dirname(__FILE__) . '/config.inc.php';

/** @var array $config */
if (!file_exists($configFile)) {
    exit('Could not load build config: ' . $configFile . PHP_EOL);
}
$config = require($configFile);
$install = new modExtraPackage(MODX_CORE_PATH, $config);
$builder = $install->process();

if (!empty($config['download'])) {
    $name = $builder->getSignature() . '.transport.zip';
    if ($content = file_get_contents(MODX_CORE_PATH . '/packages/' . $name)) {
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename=' . $name);
        header('Content-Transfer-Encoding: binary');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . strlen($content));
        exit($content);
    }
}
