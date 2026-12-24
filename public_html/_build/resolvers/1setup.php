<?php

/** @var xPDOTransport $transport */
if (!$transport->xpdo || !($transport instanceof xPDOTransport)) {
    return false;
}

/** @var modX $modx */
$modx = $transport->xpdo;
$packages = [
    'pdoTools' => [
        'version' => '2.12.0-pl',
        'service_url' => 'modstore.pro',
    ],
    'pThumb' => [
        'version' => '2.3.3-pl',
        'service_url' => 'modx.com',
    ],
    'MIGX' => [
        'version' => '3.0.0-alpha5',
        'service_url' => 'modx.com',
    ],
];

$downloadPackage = function ($src, $dst) {
    if (ini_get('allow_url_fopen')) {
        $file = @file_get_contents($src);
    } elseif (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $src);
        curl_setopt($ch, CURLOPT_HEADER, 0);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT, 180);
        $safeMode = @ini_get('safe_mode');
        $openBasedir = @ini_get('open_basedir');
        if (empty($safeMode) && empty($openBasedir)) {
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        }

        $file = curl_exec($ch);
        curl_close($ch);
    } else {
        $file = false;
    }
    // Пустой ответ или страница ошибки вместо архива не должны стать пакетом.
    if (!is_string($file) || strncmp($file, "PK\x03\x04", 4) !== 0 || file_put_contents($dst, $file) !== strlen($file)) {
        @unlink($dst);
        return false;
    }
    $zip   = new ZipArchive();
    $valid = $zip->open($dst) === true && $zip->numFiles > 0;
    if ($valid) {
        $zip->close();
    } else {
        @unlink($dst);
    }

    return $valid;
};

$installPackage = function ($packageName, $options = []) use ($modx, $downloadPackage) {
    /** @var modTransportProvider $provider */
    if (!empty($options['service_url'])) {
        $provider = $modx->getObject('transport.modTransportProvider', [
            'service_url:LIKE' => '%' . $options['service_url'] . '%',
        ]);
    }
    if (empty($provider)) {
        $provider = $modx->getObject('transport.modTransportProvider', 1);
    }
    $modx->getVersionData();
    $productVersion = $modx->version['code_name'] . '-' . $modx->version['full_version'];

    $fail = static function (string $reason) use ($packageName) {
        return [
            'success' => 0,
            'message' => "Пакет <b>{$packageName}</b> не установлен: {$reason}. Установите его в менеджере пакетов.",
        ];
    };
    if (!$provider) {
        return $fail('в MODX не настроен ни один репозиторий');
    }

    $response = $provider->request('package', 'GET', [
        'supports' => $productVersion,
        'query' => $packageName,
    ]);
    if (!$response || trim((string)$response->response) === '') {
        return $fail('репозиторий ' . $provider->get('service_url') . ' не ответил');
    }
    $foundPackages = @simplexml_load_string($response->response);
    if ($foundPackages === false) {
        return $fail('репозиторий ' . $provider->get('service_url') . ' ответил не списком пакетов');
    }
    if ($foundPackages->getName() === 'error') {
        return $fail('репозиторий ' . $provider->get('service_url') . ' ответил отказом: ' . $foundPackages->message);
    }

    foreach ($foundPackages as $foundPackage) {
        /** @var modTransportPackage $foundPackage */
        /** @noinspection PhpUndefinedFieldInspection */
        if (preg_match('#^' . $packageName . '\b#i', $foundPackage->name)) {
            $sig = explode('-', $foundPackage->signature);
            $versionSignature = explode('.', $sig[1]);
            /** @noinspection PhpUndefinedFieldInspection */
            $url = $foundPackage->location;
            $file = $modx->getOption('core_path') . 'packages/' . $foundPackage->signature . '.transport.zip';
            if (!$downloadPackage($url, $file)) {
                return $fail('архив не скачался');
            }

            // Add in the package as an object, so it can be upgraded
            $signature = (string)$foundPackage->signature;
            /** @var modTransportPackage $package */
            $package = $modx->getObject('transport.modTransportPackage', ['signature' => $signature])
                ?: $modx->newObject('transport.modTransportPackage');
            $package->set('signature', $signature);
            /** @noinspection PhpUndefinedFieldInspection */
            $package->fromArray([
                'created' => date('Y-m-d h:i:s'),
                'updated' => null,
                'state' => 1,
                'workspace' => 1,
                'provider' => $provider->get('id'),
                'source' => $foundPackage->signature . '.transport.zip',
                'package_name' => $packageName,
                'version_major' => $versionSignature[0],
                'version_minor' => !empty($versionSignature[1]) ? $versionSignature[1] : 0,
                'version_patch' => !empty($versionSignature[2]) ? $versionSignature[2] : 0,
            ]);

            if (!empty($sig[2])) {
                $r = preg_split('/([0-9]+)/', $sig[2], -1, PREG_SPLIT_DELIM_CAPTURE);
                if (is_array($r) && !empty($r)) {
                    $package->set('release', $r[0]);
                    $package->set('release_index', ($r[1] ?? '0'));
                } else {
                    $package->set('release', $sig[2]);
                }
            }

            if ($package->save() && $package->install()) {
                return [
                    'success' => 1,
                    'message' => "<b>{$packageName}</b> was successfully installed",
                ];
            }
            // Запись о неустановленном пакете мешала бы следующей попытке.
            $package->remove();
            @unlink($file);
            return $fail('MODX не смог установить архив');
        }
    }

    return $fail('в репозитории его нет');
};

$success = false;
/** @var array $options */
switch ($options[xPDOTransport::PACKAGE_ACTION]) {
    case xPDOTransport::ACTION_INSTALL:
    case xPDOTransport::ACTION_UPGRADE:
        foreach ($packages as $name => $data) {
            if (!is_array($data)) {
                $data = ['version' => $data];
            }
            $installed = $modx->getIterator('transport.modTransportPackage', ['package_name' => $name]);
            /** @var modTransportPackage $package */
            foreach ($installed as $package) {
                // Запись без даты установки — след прерванной загрузки, а не пакет.
                if ($package->get('installed') && $package->compareVersion($data['version'], '<=')) {
                    continue(2);
                }
            }
            $modx->log(modX::LOG_LEVEL_INFO, "Trying to install <b>{$name}</b>. Please wait...");
            $response = $installPackage($name, $data);
            $level = $response['success']
                ? modX::LOG_LEVEL_INFO
                : modX::LOG_LEVEL_ERROR;
            $modx->log($level, $response['message']);
        }
        $success = true;
        break;

    case xPDOTransport::ACTION_UNINSTALL:
        $success = true;
        break;
}

return $success;
