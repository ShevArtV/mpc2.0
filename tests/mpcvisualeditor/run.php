<?php
/**
 * Модульные проверки mpcVisualEditor без MODX и сети: php tests/mpcvisualeditor/run.php
 */
error_reporting(E_ALL);
spl_autoload_register(static function ($class) {
    if (strpos($class, 'MpcVEServices\\') === 0) {
        $base = __DIR__ . '/../../public_html/core/components/mpcvisualeditor/services/custom/';
        $file = $base . str_replace('\\', '/', substr($class, 14)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use MpcVEServices\Handlers\Support\EditableSettings;
use MpcVEServices\Handlers\Support\EditScope;
use MpcVEServices\Handlers\Support\FileRules;
use MpcVEServices\Handlers\Support\RemoteAddress;
use MpcVEServices\Handlers\Support\SvgCleaner;

$failed = 0;
$total = 0;
$check = static function (string $name, bool $ok) use (&$failed, &$total) {
    $total++;
    if (!$ok) {
        $failed++;
        echo "FAIL {$name}\n";
    }
};
set_error_handler(static function ($no, $text, $file, $line) use ($check) {
    if (error_reporting() & $no) {
        $check("{$text} ({$file}:{$line})", false);
    }
    return true;
});

// --- SVG
$ns = 'xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"';
$svg = '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/x.dtd">'
    . "<svg {$ns} viewBox=\"0 0 10 10\"><title>Знак</title><defs><linearGradient id=\"a\" xlink:href=\"#b\">"
    . '<stop offset="0" stop-color="#fff"/></linearGradient></defs>'
    . '<path d="M0 0h10" style="fill:url(#a)" fill="url(\'#a\')" class="c"/></svg>';
$clean = (string)SvgCleaner::clean($svg);
foreach (['viewBox="0 0 10 10"', 'Знак', 'xlink:href="#b"', 'd="M0 0h10"', 'fill:url(#a)', 'class="c"', 'stop-color'] as $part) {
    $check("svg: сохранено {$part}", strpos($clean, $part) !== false);
}
$inner = [
    '<script>x</script>', '<x-y:script xmlns:x-y="http://www.w3.org/2000/svg">x</x-y:script>',
    '<g onclick="x"/>', '<foreignObject><p>x</p></foreignObject>', '<a href="javascript:x"><path d="M0"/></a>',
    '<h:iframe xmlns:h="http://www.w3.org/1999/xhtml" src="x"/>', '<path style="fill:url(http://x/)"/>',
    '<image href="http://x/"/>', '<use href="data:x"/>', '<animate attributeName="href" to="javascript:x"/>',
    '<path fill="url( \'//x/\')"/>', '<style>@import "x"</style>', '<linearGradient href="&#106;avascript:x"/>',
    '<path e:data="x" xmlns:e="urn:e"/>', '<?x x?>', '<!-- x -->',
];
foreach ($inner as $part) {
    $out = SvgCleaner::clean("<svg {$ns}>{$part}</svg>");
    $rest = preg_replace('/xmlns(:[\w-]+)?="[^"]*"/', '', (string)$out);
    $check("svg: убрано {$part}", $out !== null && !preg_match('/script|onclick|http|data|foreign|iframe|import|<\?|<!--|\/\/x|=.x/i', $rest));
}
$check('svg: UTF-16 приводится к чистому UTF-8', strpos((string)SvgCleaner::clean(
    "\xFF\xFE" . iconv('UTF-8', 'UTF-16LE', "<svg {$ns}><script>x</script></svg>")), 'script') === false);
foreach (['', 'текст', '<svg', '<html xmlns="http://www.w3.org/1999/xhtml"/>',
    '<!DOCTYPE svg [<!ENTITY e "x">]><svg xmlns="http://www.w3.org/2000/svg">&e;</svg>'] as $bad) {
    $check('svg: отклонено ' . $bad, SvgCleaner::clean($bad) === null);
}

// --- файлы
foreach (['jpg', 'png', 'svg', 'webp', 'mp4', 'mp3', 'pdf', 'docx', 'zip'] as $ext) {
    $check("файл .{$ext} разрешён", FileRules::isStorable($ext));
}
foreach (['html', 'htm', 'xhtml', 'shtml', 'xml', 'js', 'mjs', 'css', 'php', 'phar', 'swf', 'htaccess', ''] as $ext) {
    $check("файл .{$ext} закрыт", !FileRules::isStorable($ext));
}
$check('переименование без расширения', FileRules::renamed('a/b.png', 'c') === 'c.png');
$check('переименование с тем же расширением', FileRules::renamed('a/b.png', 'c.png') === 'c.png');
$check('смена расширения закрыта', FileRules::renamed('a/b.png', 'c.html') === null);
$check('тип страницы', FileRules::isActiveType('text/html; charset=utf-8', 'png'));
$check('тип картинки', !FileRules::isActiveType('image/png', 'png') && !FileRules::isActiveType('image/svg+xml', 'svg'));

// --- настройки
foreach (['pdotools_fenom_parser', 'pdotools_fenom_php', 'upload_files', 'upload_images', 'mpcve_permission',
    'mpc_media_source', 'default_media_source', 'site_status', 'core_path', 'my_api_key', 'smtp_password'] as $key) {
    $check("настройка {$key} закрыта", EditableSettings::isForbidden($key));
}
foreach (['site_name', 'phone', 'company_address', 'emailsender', 'social_link'] as $key) {
    $check("настройка {$key} доступна", !EditableSettings::isForbidden($key));
}

// --- значения TV и права
require __DIR__ . '/stubs.php';
// Дополнительные значения (JSON: hosts, commands, image) — из файла в MPCVE_CASES.
$cases = (string)getenv('MPCVE_CASES');
$extra = $cases === '' ? [] : json_decode(file_get_contents($cases), true);
require __DIR__ . '/bindings.php';
require __DIR__ . '/access.php';

// --- адреса
foreach (['8.8.8.8', '2606:4700::1111'] as $ip) {
    $check("адрес {$ip} внешний", RemoteAddress::isPublic($ip));
}
foreach (['127.0.0.1', '10.1.1.1', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1',
    '::1', '::', 'fe80::1', 'fc00::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::', 'x'] as $ip) {
    $check("адрес {$ip} внутренний", !RemoteAddress::isPublic($ip));
}
$dns = static function (array $ips) {
    return static function () use ($ips) {
        return $ips;
    };
};
$check('внешний узел', RemoteAddress::resolve('https://example.com/a.png', $dns(['8.8.8.8'])) !== null);
$check('узел с внутренним адресом', RemoteAddress::resolve('https://example.com/', $dns(['8.8.8.8', '10.0.0.1'])) === null);
$check('узел без адреса', RemoteAddress::resolve('https://example.com/', $dns([])) === null);
foreach (['ftp://example.com/', 'file:///etc/hosts', 'gopher://example.com/', 'example.com', 'http://u:p@example.com/'] as $url) {
    $check("адрес закрыт {$url}", RemoteAddress::resolve($url, $dns(['8.8.8.8'])) === null);
}

require __DIR__ . '/hosts.php';

// --- чужие правки
$field = static function (string $name, array $path = []) {
    return EditScope::field(['type' => 'field', 'level' => 'resource', 'section' => 'hero', 'fieldName' => $name, 'path' => $path]);
};
$row = EditScope::row(['section' => 'hero', 'parentField' => 'list', 'op' => 'delete', 'idx' => 0]);
$check('то же поле', $field('title')->against($field('title')) === EditScope::SOFT);
$check('другое поле', $field('title')->against($field('text')) === null);
$check('строка против поля в списке', $field('t', [['field' => 'list', 'idx' => 0]])->against($row) === EditScope::HARD);
$check('строка против поля вне списка', $field('title')->against($row) === null);
$check('две операции над строками', $row->against($row) === EditScope::HARD);

require __DIR__ . '/previous.php';

echo PHP_VERSION . ': ' . ($total - $failed) . " PASS, {$failed} FAIL\n";
exit($failed ? 1 : 0);
