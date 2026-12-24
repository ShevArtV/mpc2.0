<?php
/** Имя узла внешней ссылки. Подключается из run.php; DNS подставной, сети нет. */

use MpcVEServices\Handlers\Support\RemoteAddress;

$any = static function () {
    return ['8.8.8.8'];
};
$resolve = static function (string $url) use ($any): ?RemoteAddress {
    return RemoteAddress::resolve($url, $any);
};
$closed = array_merge(['localhost', 'LOCALHOST', 'localhost.', 'x.localhost', 'a..example.com', 'exa mple.com',
    '127.1', '[::1]'], $extra['hosts'] ?? []);
foreach ($closed as $host) {
    $check("узел закрыт {$host}", $resolve('http://' . $host . '/a.png') === null);
}

$plain = $resolve('HTTPS://Example.COM.:8443/a%20b.png?x=1#y');
$check('узел приведён к одному виду', $plain !== null && $plain->host === 'example.com'
    && $plain->url === 'https://example.com:8443/a%20b.png?x=1'
    && $plain->curlResolve() === 'example.com:8443:8.8.8.8');
$check('адрес без пути', ($resolve('http://example.com?x=1')->url ?? '') === 'http://example.com/?x=1');
$check('внешний IPv6', ($resolve('http://[2606:4700::1111]/a')->url ?? '') === 'http://[2606:4700::1111]/a');
if (function_exists('idn_to_ascii')) {
    $check('кириллический узел', ($resolve('https://пример.рф/a.png')->host ?? '') === 'xn--e1afmkfd.xn--p1ai');
}
$check('соединение только с проверенным адресом', $plain !== null && method_exists($plain, 'isPeer')
    && $plain->isPeer('8.8.8.8') && !$plain->isPeer('127.0.0.1') && !$plain->isPeer(''));
