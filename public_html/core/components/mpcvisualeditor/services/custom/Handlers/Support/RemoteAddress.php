<?php

namespace MpcVEServices\Handlers\Support;

/** Проверенный адрес внешнего файла: только http(s) и только публичные IP. */
class RemoteAddress
{
    /** Непубличные и служебные сети IPv4. */
    private const PRIVATE_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /** Из IPv6 годится только 2000::/3, кроме туннелей и документации. */
    private const PRIVATE_V6 = ['2001::/32', '2001:db8::/32', '2002::/16'];

    public string $url;
    public string $host;
    public int $port;
    public string $ip;

    private function __construct(string $url, string $host, int $port, string $ip)
    {
        $this->url = $url;
        $this->host = $host;
        $this->port = $port;
        $this->ip = $ip;
    }

    /** @param callable|null $lookup fn(string $host): string[] — для тестов */
    public static function resolve(string $url, ?callable $lookup = null): ?self
    {
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = self::normalizeHost((string)($parts['host'] ?? ''));
        if ($host === null || !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($lookup ?: [self::class, 'lookup'])($host);
        if (!$ips) {
            return null;
        }
        foreach ($ips as $ip) {
            if (!self::isPublic($ip)) {
                return null;
            }
        }
        // Запрос идёт по адресу с уже приведённым именем: curl не должен понять его иначе.
        $url = $scheme . '://' . (strpos($host, ':') === false ? $host : '[' . $host . ']')
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '/')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
        return new self($url, $host, (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80)), $ips[0]);
    }

    /** Соединение установлено именно с проверенным адресом. */
    public function isPeer(string $ip): bool
    {
        $peer = @inet_pton($ip);
        return $peer !== false && $peer === inet_pton($this->ip);
    }

    /** Имя узла в виде, который curl и DNS поймут одинаково; null — не годится. */
    private static function normalizeHost(string $host): ?string
    {
        if ($host !== '' && $host[0] === '[') {
            $ip = strtolower(substr($host, 1, -1));
            return substr($host, -1) === ']' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? $ip : null;
        }
        if (preg_match('/[^\x00-\x7F]/', $host)) {
            $host = function_exists('idn_to_ascii')
                ? (string)idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) : '';
        }
        $host = strtolower($host);
        if (substr($host, -1) === '.') {
            $host = substr($host, 0, -1);
        }
        if (strlen($host) > 253 || !preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*$/D', $host)) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $host;
        }
        // Последняя часть — число: это сокращённая запись IP (127.1, 0x7f.1), а не имя.
        return preg_match('/(^|\.)(\d+|0x[0-9a-f]*|localhost)$/D', $host) ? null : $host;
    }

    /** Закрепление проверенного IP: curl не должен резолвить имя второй раз. */
    public function curlResolve(): string
    {
        $ip = strpos($this->ip, ':') === false ? $this->ip : '[' . $this->ip . ']';
        return $this->host . ':' . $this->port . ':' . $ip;
    }

    public static function isPublic(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        if (strlen($bin) === 4) {
            return !self::inAny($bin, self::PRIVATE_V4);
        }
        return self::inAny($bin, ['2000::/3']) && !self::inAny($bin, self::PRIVATE_V6);
    }

    /** @return string[] */
    private static function lookup(string $host): array
    {
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? '';
        }
        $ips = array_values(array_filter($ips));
        if (!$ips) {
            // Имена из hosts DNS не отдаёт.
            $ips = gethostbynamel($host) ?: [];
        }
        // IPv4 первым: у многих серверов нет исходящего IPv6.
        usort($ips, static function ($a, $b) {
            return (strpos($a, ':') !== false) <=> (strpos($b, ':') !== false);
        });
        return $ips;
    }

    private static function inAny(string $bin, array $networks): bool
    {
        foreach ($networks as $network) {
            [$base, $bits] = explode('/', $network);
            $baseBin = inet_pton($base);
            if (strlen($baseBin) !== strlen($bin)) {
                continue;
            }
            $bytes = intdiv((int)$bits, 8);
            $rest = (int)$bits % 8;
            if (strncmp($bin, $baseBin, $bytes) !== 0) {
                continue;
            }
            $mask = $rest === 0 ? 0 : (0xff << (8 - $rest)) & 0xff;
            if ($rest === 0 || (ord($bin[$bytes]) & $mask) === (ord($baseBin[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }
}
