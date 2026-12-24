<?php

namespace MpcVEServices\Handlers\Support;

/**
 * Скачивание файла по внешней ссылке. Каждый переход проверяется заново, как исходный
 * адрес, поэтому публичный сайт не может увести запрос во внутреннюю сеть.
 */
class SafeDownloader
{
    public const ERR_UNSAFE = 'unsafe';
    public const ERR_TOOLARGE = 'toolarge';
    public const ERR_HTTP = 'http';
    public const ERR_FAILED = 'failed';

    private const MAX_REDIRECTS = 5;
    private const HARD_LIMIT = 104857600;

    private int $maxBytes;
    private int $timeout;
    /** @var callable|null */
    private $lookup;

    public string $error = '';
    public string $contentType = '';
    /** Адрес, с которого в итоге отдан файл. */
    public string $finalUrl = '';

    public function __construct(int $maxBytes, int $timeout, ?callable $lookup = null)
    {
        $this->maxBytes = $maxBytes > 0 ? $maxBytes : self::HARD_LIMIT;
        $this->timeout = max(1, $timeout);
        $this->lookup = $lookup;
    }

    /** Содержимое файла; null — не скачан, причина в $error. */
    public function fetch(string $url): ?string
    {
        $deadline = microtime(true) + $this->timeout;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $address = RemoteAddress::resolve($url, $this->lookup);
            if ($address === null) {
                return $this->fail(self::ERR_UNSAFE);
            }
            $left = (int)ceil($deadline - microtime(true));
            if ($left <= 0) {
                return $this->fail(self::ERR_FAILED);
            }
            [$body, $next] = $this->request($address, $left);
            if ($next === '') {
                $this->finalUrl = $url;
                return $body;
            }
            $url = $next;
        }
        return $this->fail(self::ERR_HTTP);
    }

    /** @return array{0:?string,1:string} тело и адрес перехода ('' — перехода нет) */
    private function request(RemoteAddress $address, int $timeout): array
    {
        $body = '';
        $tooLarge = false;
        $ch = curl_init($address->url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE        => [$address->curlResolve()],
            CURLOPT_PROXY          => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; mpcVisualEditor)',
            CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$body, &$tooLarge) {
                if (strlen($body) + strlen($chunk) > $this->maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $done = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $next = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $peer = (string)curl_getinfo($ch, CURLINFO_PRIMARY_IP);
        curl_close($ch);

        if ($peer !== '' && !$address->isPeer($peer)) {
            return [$this->fail(self::ERR_UNSAFE), ''];
        }
        if ($status >= 300 && $status < 400 && $next !== '') {
            return [null, $next];
        }
        if ($tooLarge) {
            return [$this->fail(self::ERR_TOOLARGE), ''];
        }
        if ($status >= 300) {
            return [$this->fail(self::ERR_HTTP), ''];
        }
        if ($done === false || $body === '' || $peer === '') {
            return [$this->fail(self::ERR_FAILED), ''];
        }
        $this->contentType = strtolower(trim(explode(';', $type)[0]));
        return [$body, ''];
    }

    private function fail(string $code)
    {
        $this->error = $code;
        return null;
    }
}
