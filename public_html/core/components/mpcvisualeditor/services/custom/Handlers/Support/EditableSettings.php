<?php

namespace MpcVEServices\Handlers\Support;

/**
 * Настройки, которые разрешено менять с витрины: размечены в шаблоне (data-mpc-info)
 * или перечислены в mpcve_editable_settings. Настройки ядра, парсера, загрузки файлов и
 * самих mpc/mpcVE закрыты всегда — даже если попали в список.
 */
class EditableSettings
{
    private const FORBIDDEN = '/^(
        pdotools_|upload_|mpcve_|mpc_|session_|cache_|proxy_|mail_|password_|principal_targets|
        rb_|manager_|filemanager_|allow_|core_|base_path|assets_path|compress_|log_|friendly_|
        default_|site_status|site_unavailable|site_start|error_page|unauthorized_|http_host|
        modx_|parser_|settings_|extension_|package|phpthumb_|register_|forgot_|user_|
        access_|ace\.|automatic_|udperms_|use_|which_|request_|blocked_|failed_login_|
        automatic_|cultureKey|locale|global_duplicate|set_header|static_elements
    )|(_path|_paths|_key|_secret|_token|_password|_pass|_permission|_class|_handler)$/xi';

    private \modX $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    public function isAllowed(string $key): bool
    {
        return $key !== '' && !self::isForbidden($key)
            && (in_array($key, (new TemplateMarkers($this->modx))->settingKeys(), true)
                || in_array($key, $this->extra(), true));
    }

    public static function isForbidden(string $key): bool
    {
        return preg_match(self::FORBIDDEN, $key) === 1;
    }

    /** @return string[] настройки, добавленные владельцем сайта сверх разметки */
    public function extra(): array
    {
        return NameList::fromOption($this->modx, 'mpcve_editable_settings');
    }
}
