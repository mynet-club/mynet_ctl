<?php

namespace App\Services\Release;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class TenantDownload
{
    // Untrusted display hint only. Never use this for storage lookup or authorization.
    public static function domain(): ?string
    {
        // Validate before Laravel's TrimStrings can hide trailing control characters.
        parse_str((string) request()->server('QUERY_STRING'), $query);
        $host = $query['tenant'] ?? null;
        if (! is_string($host) || ! preg_match('/\.[a-z][a-z0-9-]*$/iD', $host)
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        return strtolower($host);
    }

    public static function suffix(string $separator = '?'): string
    {
        return ($host = self::domain()) ? $separator.'tenant='.$host : '';
    }

    public static function send(string $path, string $file): BinaryFileResponse
    {
        $host = self::domain();
        if (! $host || str_ends_with($file, '.sig') || strlen($file.'@'.$host) > 255) {
            return response()->download($path, $file);
        }

        $name = preg_replace('/(\.tar\.gz|\.[^.]+)$/iD', '@'.$host.'$1', $file);
        $response = response()->download($path, $name);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
