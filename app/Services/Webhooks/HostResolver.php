<?php

namespace App\Services\Webhooks;

/**
 * DNS lookup for webhook hosts (WebhookUrlGuard). Bound in the container so tests swap in a fixed map and never touch
 * DNS. Returns every A and AAAA address of $host; [] when it does not resolve.
 */
class HostResolver
{
    /** @return list<string> */
    public function resolve(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
