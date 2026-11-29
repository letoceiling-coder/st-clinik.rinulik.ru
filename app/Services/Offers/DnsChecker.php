<?php

namespace App\Services\Offers;

class DnsChecker
{
    public function hasMail(string $domain): bool
    {
        $domain = strtolower(trim($domain, '.'));

        if ($domain === '') {
            return false;
        }

        return @checkdnsrr($domain, 'MX') || @checkdnsrr($domain, 'A');
    }
}
