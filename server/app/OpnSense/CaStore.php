<?php

namespace App\OpnSense;

use RuntimeException;

/**
 * Materializes custom CA certificates (stored in the DB) as files for cURL.
 * Files are content-addressed and therefore safe to share between workers.
 */
final class CaStore
{
    public static function path(string $pem): string
    {
        $pem = trim($pem)."\n";
        if (! str_contains($pem, '-----BEGIN CERTIFICATE-----')) {
            throw new RuntimeException('invalid CA certificate');
        }
        $dir = storage_path('app/private/ca');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('cannot create CA directory');
        }
        $file = $dir.'/'.hash('sha256', $pem).'.pem';
        if (! is_file($file)) {
            $tmp = $file.'.'.bin2hex(random_bytes(4));
            file_put_contents($tmp, $pem);
            @chmod($tmp, 0600);
            rename($tmp, $file);
        }

        return $file;
    }

    public static function isValid(string $pem): bool
    {
        if (! str_contains($pem, '-----BEGIN CERTIFICATE-----')) {
            return false;
        }
        if (function_exists('openssl_x509_read')) {
            return @openssl_x509_read($pem) !== false;
        }

        return true;
    }
}
