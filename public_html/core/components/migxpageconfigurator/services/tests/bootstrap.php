<?php

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__, 6) . '/vendor/autoload.php'; // инструменты: composer install в корне

// Временные файлы тестов лежат в своём каталоге и удаляются вместе с процессом.
(static function (): void {
    $dir = (getenv('TMPDIR') ?: '/tmp') . '/mpc_tests_' . getmypid();
    if (!@mkdir($dir)) {
        return;
    }
    putenv('TMPDIR=' . $dir);
    $owner = getmypid();
    register_shutdown_function(static function () use ($dir, $owner): void {
        if (getmypid() !== $owner) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    });
})();

// В рантайме MODX определяет MODX_CORE_PATH сам; в юнит-окружении его нет.
// Указываем во временную папку — код, который его использует (напр.
// FieldWriter::invalidateParsed), безопасно сделает no-op на отсутствующем parsed/.
if (!defined('MODX_CORE_PATH')) {
    define('MODX_CORE_PATH', sys_get_temp_dir() . '/mpc_test_core/');
}

// Заглушка modX — базовый класс, от которого наследует ModxStub
if (!class_exists('modX')) {
    class modX
    {
        const LOG_LEVEL_FATAL = 0;
        const LOG_LEVEL_ERROR = 1;
        const LOG_LEVEL_WARN = 2;
        const LOG_LEVEL_INFO = 3;
        const LOG_LEVEL_DEBUG = 4;

        public object $event;
        public object $cacheManager;

        public function __construct()
        {
            $this->event = new stdClass();
            $this->event->returnedValues = [];
            $this->cacheManager = new stdClass();
        }

        public function getOption(string $key, $default = null, $defaultValue = null)
        {
            return $defaultValue ?? $default;
        }

        public function invokeEvent(string $name, array $params = []): void {}

        public function getObject(string $class, $conditions = null): ?object
        {
            return null;
        }

        public function newObject(string $class): object
        {
            return new \MpcTests\Stubs\ModxObjectStub($class);
        }

        public function newQuery(string $class): object
        {
            return new \MpcTests\Stubs\ModxQueryStub();
        }

        public function addPackage(string $name, string $path, ?string $tablePrefix = null): bool
        {
            return true;
        }

        public function log(int $level, string $msg): void {}
    }
}

// Минимальная заглушка modResource — чтобы ModxObjectStub проходил type-hint
// `\modResource` (напр. FieldWriter::copySectionsFromType). Методов нет — всё в
// ModxObjectStub, который её наследует.
if (!class_exists('modResource')) {
    class modResource {}
}

require_once __DIR__ . '/Stubs/ModxObjectStub.php';
require_once __DIR__ . '/Stubs/ModxStub.php';
require_once __DIR__ . '/Stubs/LoggingSpy.php';

// PSR-4 для соседнего компонента mpcVisualEditor (другой namespace, своего
// автолоадера в тестах нет). Тесты Unit/Mpcve грузят хендлеры, а те тянут
// MpcVEServices\Handlers\Support\* — резолвим как в рантайме (autoload.php mpcVE).
spl_autoload_register(static function (string $class): void {
    $prefix = 'MpcVEServices\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $rel = substr($class, strlen($prefix));
    $file = dirname(__DIR__, 3)
        . '/mpcvisualeditor/services/custom/' . str_replace('\\', '/', $rel) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
