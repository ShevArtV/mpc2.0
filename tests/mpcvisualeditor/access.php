<?php
/** Права на ресурс: какая политика и в каком контексте спрашивается. Подключается из run.php. */

use MpcVEServices\Handlers\Support\ResourceAccess;

/**
 * $page и $manager — политика группы ресурсов на сайте и в админке,
 * $rights — права менеджера: контекст => список.
 */
$access = static function (array $page, array $manager, array $rights): ResourceAccess {
    return new ResourceAccess(new \modX(['web' => $page, 'mgr' => $manager], $rights));
};
$full = ['load', 'view', 'save'];
$view = ['load', 'view'];
$rights = ['web' => ['mpcve_edit'], 'mgr' => ['save_document']];
$shared = ['web' => ['mpcve_edit', 'mpcve_edit_global'], 'mgr' => ['save_document']];

$check('правка: save только в админке', $access($view, $full, $rights)->canEdit(5));
$check('правка: save в обоих контекстах', $access($full, $full, $rights)->canEdit(5));
$check('правка: save только на сайте', !$access($full, $view, $rights)->canEdit(5));
$check('правка: страница не видна на сайте', !$access([], $full, $rights)->canEdit(5));
$check('правка: нет save_document', !$access($full, $full, ['web' => ['mpcve_edit'], 'mgr' => []])->canEdit(5));
$check('правка: save_document не в админке',
    !$access($full, $full, ['web' => ['mpcve_edit', 'save_document'], 'mgr' => []])->canEdit(5));
$check('правка: нет mpcve_edit на сайте',
    !$access($full, $full, ['web' => [], 'mgr' => ['save_document', 'mpcve_edit']])->canEdit(5));
$check('общий ресурс: нужно отдельное право', !$access($view, $full, $rights)->canEditShared(5));
$check('общий ресурс: право есть', $access($view, $full, $shared)->canEditShared(5));
$check('просмотр без save', $access($view, $view, $rights)->canView(5));
$check('просмотр: ресурс закрыт в админке', !$access($view, [], $rights)->canView(5));

// Запись поля ресурса: ядро спрашивает save по текущему контексту.
if (method_exists(ResourceAccess::class, 'asManager')) {
    $modx = new \modX(['web' => $view, 'mgr' => $full], $rights);
    $guard = new ResourceAccess($modx);
    $check('запись идёт по правам админки', $guard->asManager(static function () use ($modx) {
        return $modx->context->get('key');
    }) === 'mgr');
    try {
        $guard->asManager(static function () {
            throw new RuntimeException('x');
        });
    } catch (RuntimeException $e) {
        $check('контекст возвращён после ошибки', $modx->context->get('key') === 'web');
    }
} else {
    $check('запись идёт по правам админки', false);
}
