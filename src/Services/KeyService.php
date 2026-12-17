<?php


namespace Kesify\MicroserviceSkeleton\Services;


use Illuminate\Support\Str;

class KeyService
{
    public function __construct()
    {
    }

    public function createAlphanumericCode($length = 4): string
    {
        $token = '';
        $length = max(0, (int) $length);

        for ($i = 0; $i < $length; $i++) {
            $token .= (string) random_int(0, 9);
        }

        return $token;
    }

    public function createToken($length = 255): string
    {
        $token = '';
        $chars = '1234567890ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz&%$!#=';
        $max = strlen($chars) - 1;
        $length = max(0, (int) $length);

        for ($i = 0; $i < $length; $i++) {
            $token .= $chars[random_int(0, $max)];
        }

        return $token;
    }

    public function createTokenWithoutSpecialCharacters($length = 255): string
    {
        return Str::random(max(0, (int) $length));
    }

    public function generateName($length = 32): string
    {
        return Str::random(max(0, (int) $length));
    }
}
