<?php

namespace App\Service;

class PushEndpointResolver
{
    public function resolve(string $host): ?string
    {
        $ipv4 = gethostbynamel($host);
        if ($ipv4 !== false && $ipv4 !== []) {
            return $ipv4[0];
        }

        $ipv6 = dns_get_record($host, DNS_AAAA);

        return $ipv6[0]['ipv6'] ?? null;
    }
}
