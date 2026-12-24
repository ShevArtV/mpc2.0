<?php
/** Команды MODX в значениях TV. Подключается из run.php; разбор строки — как в modTemplateVar ядра. */

use MpcVEServices\Handlers\Support\EditableTv;

$makeTv = static function (string $type): \modTemplateVar {
    return new \modTemplateVar($type);
};
$text = $makeTv('text');
$commands = ['@SELECT 1', ' @chunk a', '@INHERIT', "\n@FILE x", '@DOCUMENT 1', '@RESOURCE 1', '@DIRECTORY /'];
foreach (array_merge($commands, $extra['commands'] ?? []) as $value) {
    $check('команда в значении: ' . addcslashes($value, "\0..\37"), EditableTv::isBinding($text, $value));
}
foreach (['@company', '@nickname и ещё текст', 'mail@example.com', '', 'текст @SELECT', null, 5] as $value) {
    $check('обычное значение: ' . $value, !EditableTv::isBinding($text, $value));
}

$image = $makeTv('image');
foreach ($extra['image'] ?? [] as $value) {
    $check("команда в картинке: {$value}", EditableTv::isBinding($image, $value));
}
$check('обычная картинка', !EditableTv::isBinding($image, '[{"src":"/a.png","alt":"Фото"}]'));
$check('составная TV', !EditableTv::isBinding($makeTv('migx'), '[{"src":"/a.png"}]'));
