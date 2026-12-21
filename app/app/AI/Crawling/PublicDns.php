<?php

namespace App\AI\Crawling;

class PublicDns
{
    /** @return list<string> */
    public function addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }
        if ($addresses === [] || count($addresses) > 32) {
            throw new CrawlFailure('The website DNS could not be resolved safely.');
        }

        return array_values(array_unique($addresses));
    }
}
