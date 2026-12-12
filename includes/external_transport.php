<?php

final class CoreExternalTransport
{
    private static ?Closure $httpAdapter = null;
    private static ?Closure $mailAdapter = null;

    public static function useTestAdapters(?Closure $http = null, ?Closure $mail = null): void
    {
        if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
            throw new LogicException('Test adapters require the PHP CLI.');
        }
        self::$httpAdapter = $http;
        self::$mailAdapter = $mail;
    }

    /** @return array{string|false, string, int} */
    public static function http(string $url, array $options): array
    {
        if (self::$httpAdapter !== null) {
            return (self::$httpAdapter)($url, $options);
        }

        $handle = curl_init($url);
        try {
            curl_setopt_array($handle, $options + [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'VenuxCore/2.0 (+https://venuxserver.com)',
            ]);
            $body = curl_exec($handle);
            return [$body, curl_error($handle), curl_getinfo($handle, CURLINFO_HTTP_CODE)];
        } finally {
            curl_close($handle);
        }
    }

    public static function mail(string $recipient, string $subject, string $text, Closure $deliver): array
    {
        if (self::$mailAdapter !== null) {
            return (self::$mailAdapter)($recipient, $subject, $text);
        }
        return $deliver();
    }
}
