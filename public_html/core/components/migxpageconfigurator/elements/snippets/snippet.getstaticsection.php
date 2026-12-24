<?php
use MpcServices\Mpc;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 * @var \modX $modx
 * @var string|null $lang_key
 * @var string $section_name
 */
$corePath = $modx->getOption('core_path', '', MODX_CORE_PATH);

require_once $corePath . 'components/migxpageconfigurator/services/vendor/autoload.php';
$Mpc = Mpc::instance($modx);

$config = '';
if ($lang_key) {
    $config = $Mpc->render->getPolylangTVById($Mpc->render->properties['staticBlocksPageId'], $lang_key, $Mpc->render->properties['commonConfigTvId']);
} else {
    $config = $Mpc->render->getTVById($Mpc->render->properties['staticBlocksPageId'], $Mpc->render->properties['commonConfigTvId']);
}

if ($config) {
    $config = json_decode($config, 1);
    if (!empty($config)) {
        foreach ($config as $section) {
            if ($section['MIGX_formname'] === $section_name) {
                foreach ($section as $k => $v) {
                    if (!is_array($v) && strpos($v, '[{') !== false) {
                        $section[$k] = $Mpc->render->jsonDecodeValue(json_decode($v, 1));
                    }
                }
                // Каскад настроек/стилей: отложенные поля static-секции резолвятся
                // здесь, поэтому ресурсные значения накладываем именно сейчас,
                // иначе они перетираются статикой из staticBlocksPage.
                $rid = $modx->resource instanceof \modResource ? (int)$modx->resource->get('id') : 0;
                // Сразу после обновления opcache ещё может отдавать прежний класс Render без fenomGuard.
                $guard = $Mpc->render->fenomGuard ?? new \MpcServices\Handlers\FenomDataGuard((string)$modx->getOption('mpc_fenom_allowed_fields', null, ''));
                return $guard->neutralize($Mpc->render->applyResourceCascade($section, $rid));
            }
        }
    }
}
