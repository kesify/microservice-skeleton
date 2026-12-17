<?php

namespace Kesify\MicroserviceSkeleton\Support;

class GatewaySigner
{
    public static function canonical(array $parts): string
    {
        ksort($parts);

        $lines = [];
        foreach ($parts as $key => $value) {
            $lines[] = $key . '=' . $value;
        }

        return implode("\n", $lines);
    }

    public static function sign(string $payload, string $secret): string
    {
        return hash_hmac('sha256', $payload, $secret);
    }
}
