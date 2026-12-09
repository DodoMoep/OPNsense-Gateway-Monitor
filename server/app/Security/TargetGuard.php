<?php

namespace App\Security;

use App\Support\IpUtils;

/**
 * SSRF protection for outbound requests (firewall APIs, webhooks).
 *
 * - Only http/https.
 * - Hostnames are resolved once; every resolved address is checked against the blocklist
 *   (loopback, link-local incl. cloud metadata, multicast, unspecified).
 * - The checked address is returned so callers can pin the connection to it
 *   (CURLOPT_RESOLVE) and avoid DNS rebinding between check and request.
 * - Private RFC1918/ULA ranges are allowed for firewall targets because firewalls are
 *   usually reached over VPN; only authorized administrators can configure targets.
 */
class TargetGuard
{
    /** @var (callable(string): list<string>)|null */
    private $resolver;

    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver;
    }

    /**
     * @return array{scheme:string, host:string, port:int, ips:list<string>}
     *
     * @throws BlockedTargetException
     */
    public function check(string $url, bool $allowPrivate = true): array
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host']) || empty($parts['scheme'])) {
            throw new BlockedTargetException('invalid_url');
        }
        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['https', 'http'], true)) {
            throw new BlockedTargetException('scheme_not_allowed');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new BlockedTargetException('credentials_in_url');
        }
        $host = trim($parts['host'], '[]');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        return ['scheme' => $scheme] + $this->checkHost($host, $port, $allowPrivate);
    }

    /**
     * Host check for non-HTTP targets (SMTP). Same rules as {@see check()}.
     *
     * @return array{host:string, port:int, ips:list<string>}
     *
     * @throws BlockedTargetException
     */
    public function checkHost(string $host, int $port, bool $allowPrivate = true): array
    {
        $host = trim(strtolower($host), '[] ');
        if ($host === '' || $port < 1 || $port > 65535 || preg_match('/[^a-z0-9.:\-]/', $host)) {
            throw new BlockedTargetException('invalid_url');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolve($host);
        if ($ips === []) {
            throw new BlockedTargetException('unresolvable_host');
        }

        foreach ($ips as $ip) {
            foreach ((array) config('ogm.security.blocked_cidrs', []) as $cidr) {
                if (IpUtils::inCidr($ip, $cidr)) {
                    throw new BlockedTargetException('blocked_address');
                }
            }
            if (! $allowPrivate && IpUtils::isPrivate($ip)) {
                throw new BlockedTargetException('private_address_not_allowed');
            }
        }

        return ['host' => $host, 'port' => $port, 'ips' => array_values($ips)];
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($host);
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (isset($record['ip'])) {
                $ips[] = $record['ip'];
            } elseif (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        if ($ips === []) {
            $v4 = @gethostbynamel($host);
            $ips = $v4 ?: [];
        }

        return array_values(array_unique($ips));
    }
}
