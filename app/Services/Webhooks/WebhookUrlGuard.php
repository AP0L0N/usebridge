<?php

namespace App\Services\Webhooks;

/**
 * Where a webhook may point (checked when it is saved and again before every attempt, because DNS can change):
 * https only, no user:password@, at most MAX_LENGTH characters, and every address the host resolves to must be
 * public. Refused: private (10/8, 172.16/12, 192.168/16), loopback, link-local (incl. 169.254.169.254 metadata),
 * CGNAT (100.64/10), "this network", benchmarking, documentation, multicast, reserved and broadcast ranges; IPv6
 * loopback, unspecified, ULA (fc00::/7), link-local (fe80::/10), multicast, documentation, NAT64 and IPv4-mapped /
 * IPv4-compatible forms of a refused IPv4 address.
 */
class WebhookUrlGuard
{
    public const MAX_LENGTH = 2048;

    /** @var list<string> */
    private const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
    ];

    /** @var list<string> */
    private const BLOCKED_V6 = [
        '::/128', '::1/128', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16',
        'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * null when $url may be used, else why not (safe to show: never the resolved address).
     *
     * @param  list<string>|null  $addresses  filled with the host's addresses when the URL is allowed
     */
    public function problem(string $url, ?array &$addresses = null): ?string
    {
        $addresses = [];
        if (mb_strlen($url) > self::MAX_LENGTH) {
            return 'The URL may be at most '.self::MAX_LENGTH.' characters.';
        }
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return 'Enter a full URL, like https://example.com/hook.';
        }
        if (strtolower($parts['scheme']) !== 'https') {
            return 'The URL must start with https://.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The URL must not contain a user name or password.';
        }
        $host = strtolower(trim($parts['host'], '[]'));
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolver->resolve($host);
        if ($ips === []) {
            return 'The host does not resolve.';
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                return 'The URL points to a private or reserved address.';
            }
        }
        $addresses = $ips;

        return null;
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return ! self::inAny($ip, self::BLOCKED_V4);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }
        $packed = (string) inet_pton($ip);
        // IPv4-mapped (::ffff:a.b.c.d) and IPv4-compatible (::a.b.c.d): judge the embedded IPv4 address.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff") || str_starts_with($packed, str_repeat("\0", 12))) {
            $v4 = (string) inet_ntop(substr($packed, 12));
            if (! in_array($ip, ['::', '::1'], true)) {
                return self::isPublic($v4);
            }
        }

        return ! self::inAny($ip, self::BLOCKED_V6);
    }

    /** @param  list<string>  $cidrs */
    private static function inAny(string $ip, array $cidrs): bool
    {
        $packed = (string) inet_pton($ip);
        foreach ($cidrs as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $netPacked = (string) inet_pton($net);
            if (strlen($netPacked) !== strlen($packed)) {
                continue;
            }
            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($packed, 0, $bytes) !== substr($netPacked, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($packed[$bytes]) ^ ord($netPacked[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }

        return false;
    }
}
