<?php

namespace App\Shared\Helpers;

/**
 * Deteksi URL yang menunjuk layanan lokal server (SSRF).
 * Jaringan privat/Docker sengaja diizinkan untuk agen internal yang di-host sendiri;
 * yang ditolak hanya loopback, link-local/metadata, dan alamat tak tentu.
 */
final class SafeOutboundUrl
{
    public static function targetsLocalHost(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (!$parts || empty($parts['host'])) {
            return true;
        }

        if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return true;
        }

        $host = strtolower(trim($parts['host'], '[]'));

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);

        foreach ($ips as $ip) {
            $binary = @inet_pton($ip);
            if ($binary === false) {
                continue;
            }

            // IPv4-mapped IPv6 (::ffff:127.0.0.1) harus diperiksa sebagai IPv4.
            if (strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")) {
                $binary = substr($binary, 12);
            }

            if (strlen($binary) === 4) {
                $first = ord($binary[0]);
                $second = ord($binary[1]);
                if ($first === 127 || $first === 0 || ($first === 169 && $second === 254)) {
                    return true;
                }
                continue;
            }

            if ($binary === str_repeat("\0", 15) . "\x01" || $binary === str_repeat("\0", 16)) {
                return true; // ::1 dan ::
            }

            if (ord($binary[0]) === 0xfe && (ord($binary[1]) & 0xc0) === 0x80) {
                return true; // fe80::/10
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private static function resolve(string $host): array
    {
        $ips = @gethostbynamel($host) ?: [];

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (!empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return $ips;
    }
}
