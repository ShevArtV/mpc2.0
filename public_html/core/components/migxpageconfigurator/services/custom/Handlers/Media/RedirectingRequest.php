<?php

namespace MpcServices\Handlers\Media;

/**
 * HTTP-запрос с ручным проходом по редиректам: адрес каждого шага проверяется
 * до соединения. cURL сам этого не умеет — при FOLLOWLOCATION он уходит на
 * новый адрес без нашего ведома.
 */
class RedirectingRequest
{
    public const MAX_REDIRECTS = 5;

    /** @var callable fn(string $url): ?array — опции cURL для адреса; null — адрес запрещён */
    private $prepare;

    public function __construct(callable $prepare)
    {
        $this->prepare = $prepare;
    }

    /**
     * @param array $options опции cURL, общие для всех шагов
     * @return array{blocked:bool,content:string|false,errno:int,code:int,type:string,url:string}
     */
    public function run(string $url, array $options): array
    {
        $result = [];
        for ($step = 0; $step <= self::MAX_REDIRECTS; $step++) {
            $own = ($this->prepare)($url);
            if ($own === null) {
                return ['blocked' => true, 'content' => false, 'errno' => 0, 'code' => 0, 'type' => '', 'url' => $url];
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, $own + $options);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            $content = curl_exec($ch);
            $next    = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $result  = [
                'blocked' => false,
                'content' => $content,
                'errno'   => curl_errno($ch),
                'code'    => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'type'    => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
                'url'     => $url,
            ];
            curl_close($ch);
            if ($next === '' || $result['errno'] !== 0) {
                return $result;
            }
            $url = $next;
        }
        // Редиректов больше допустимого: тело последнего ответа — не файл.
        return ['content' => false, 'errno' => CURLE_TOO_MANY_REDIRECTS, 'type' => ''] + $result;
    }
}
