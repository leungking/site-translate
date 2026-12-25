<?php

namespace Hooey\SiteTranslate;

/**
 * SSRF guard for the admin-configured LibreTranslate URL.
 *
 * The URL is admin-entered, but a typo'd or pasted value must never
 * turn the server into a probe for cloud metadata endpoints.
 * Rules: http/https only; link-local / metadata addresses are
 * always blocked (169.254.0.0/16 incl. 169.254.169.254,
 * 100.100.100.200, fd00:ec2::254, metadata.google.internal);
 * hostnames resolving into those ranges are blocked too.
 * Loopback is explicitly allowed: the production instance is a
 * self-hosted LibreTranslate at http://127.0.0.1:5000.
 */
class LibreUrl
{
    /** @return string|null error message, or null when acceptable */
    public static function validate(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return 'LibreTranslate 地址须以 http:// 或 https:// 开头。';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'LibreTranslate 地址不能带用户名/密码。';
        }
        if (self::isBlockedHost($host)) {
            return 'LibreTranslate 地址指向被禁止的元数据/链路本地地址。';
        }
        // Hostname (not an IP literal): block if it resolves into a
        // metadata/link-local range (DNS rebinding / pasted names).
        if (!filter_var($host, FILTER_VALIDATE_IP) && !self::isLoopbackHost($host)) {
            $ips = @gethostbynamel($host) ?: [];
            $aaaa = @dns_get_record($host, DNS_AAAA) ?: [];
            foreach ($aaaa as $rec) {
                if (!empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
            foreach ($ips as $ip) {
                if (self::isBlockedIp($ip)) {
                    return 'LibreTranslate 地址解析到被禁止的元数据/链路本地地址。';
                }
            }
        }

        return null;
    }

    /** True when the URL points at this machine (text stays local). */
    public static function isLoopback(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        return self::isLoopbackHost($host);
    }

    private static function isLoopbackHost(string $host): bool
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }
        if ($host === '::1') {
            return true;
        }
        // 127.0.0.0/8
        return (bool) preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host);
    }

    private static function isBlockedHost(string $host): bool
    {
        if (in_array($host, ['metadata.google.internal', 'metadata', 'instance-data'], true)) {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_IP) ? self::isBlockedIp($host) : false;
    }

    private static function isBlockedIp(string $ip): bool
    {
        if (str_contains($ip, ':')) {
            $bin = @inet_pton($ip);
            if ($bin === false) {
                return true;
            }
            // fe80::/10 link-local, fd00:ec2::254 (AWS IMDS IPv6)
            if ((ord($bin[0]) === 0xfe && (ord($bin[1]) & 0xc0) === 0x80)) {
                return true;
            }

            return $bin === inet_pton('fd00:ec2::254');
        }
        $long = ip2long($ip);
        if ($long === false) {
            return true;
        }
        // 169.254.0.0/16 link-local (incl. 169.254.169.254 metadata)
        if (($long & 0xffff0000) === ip2long('169.254.0.0')) {
            return true;
        }
        // Alibaba Cloud metadata
        return $ip === '100.100.100.200';
    }
}
