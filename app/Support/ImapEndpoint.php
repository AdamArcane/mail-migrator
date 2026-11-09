<?php

namespace App\Support;

class ImapEndpoint
{
    public static function valid(string $host, int $port, string $security, string $login): bool
    {
        return MigrationDestination::validEndpoint($host, $login)
            && (($security === 'tls' && $port === 993) || ($security === 'starttls' && $port === 143));
    }

    public static function port(string $security): int
    {
        return $security === 'starttls' ? 143 : 993;
    }

    public static function publicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $ip = (int) sprintf('%u', ip2long($address));
        foreach ([['0.0.0.0', 8], ['100.64.0.0', 10], ['169.254.0.0', 16], ['192.0.0.0', 24],
            ['192.0.2.0', 24], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 3]] as [$network, $bits]) {
            $mask = (0xffffffff << (32 - $bits)) & 0xffffffff;
            if (($ip & $mask) === ((int) sprintf('%u', ip2long($network)) & $mask)) return false;
        }
        return true;
    }

    protected function records(string $host): array
    {
        $records = @dns_get_record($host, DNS_A);
        return is_array($records) ? $records : [];
    }

    public function resolve(string $host): string
    {
        $records = $this->records($host);
        if (! is_array($records) || $records === []) throw new \RuntimeException('IMAP server is unavailable.');
        $addresses = array_values(array_unique(array_column($records, 'ip')));
        if ($addresses === [] || ! array_all($addresses, self::publicAddress(...))) {
            throw new \RuntimeException('IMAP server must resolve to a public IPv4 address.');
        }
        return $addresses[0];
    }
}
