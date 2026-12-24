<?php

namespace MpcVEServices\Handlers;

use MpcVEServices\Mpcve;

/**
 * База экшен-хендлеров фронт-коннектора: общий конструктор (\modX + Mpcve) и
 * хелперы ответа ok()/err(). Хендлеры с особым форматом ответа (LockHandler,
 * FileManager/ImageUpload с собственным fallback-сообщением) переопределяют их.
 *
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
abstract class BaseHandler
{
    protected \modX $modx;
    protected Mpcve $mpcve;

    public function __construct(\modX $modx, Mpcve $mpcve)
    {
        $this->modx  = $modx;
        $this->mpcve = $mpcve;
    }

    protected function ok(string $message = '', array $data = []): array
    {
        return ['success' => true, 'message' => $message, 'data' => $data];
    }

    protected function err(string $message): array
    {
        return ['success' => false, 'message' => $message, 'data' => []];
    }

    /** Отказ с текстом из лексикона пакета. */
    protected function deny(string $key = 'mpcve_err_permission'): array
    {
        return $this->err((string)$this->modx->lexicon($key));
    }

    /** Страница, с которой пришёл запрос. */
    protected function pageId(array $request): int
    {
        $id = $request['resourceId'] ?? 0;
        $id = is_scalar($id) ? (int)$id : 0;
        return $id <= 0 && $this->modx->resource ? (int)$this->modx->resource->get('id') : $id;
    }
}
