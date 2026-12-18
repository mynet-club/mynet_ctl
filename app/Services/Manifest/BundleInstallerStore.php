<?php

namespace App\Services\Manifest;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class BundleInstallerStore
{
    public static function url(string $edition, string $file): string
    {
        return "/d/v2/{$edition}/installers/{$file}";
    }

    public static function directory(string $edition, string $file): string
    {
        if (! isset(ReleaseManifestService::EDITION_RULES[$edition])
            || ! preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]{0,190}\.(tgz|pkg|exe|ipk|apk)$/D', $file)) {
            throw new RuntimeException('Invalid bundle installer identity');
        }

        return "bundle-installers/{$edition}/{$file}";
    }

    public static function publish(string $edition, string $file, string $bytes, string $signature): bool
    {
        $disk = Storage::disk('local');
        $directory = self::directory($edition, $file);
        $tmp = $directory.'.'.bin2hex(random_bytes(8));
        try {
            if (! $disk->put($tmp.'/artifact', $bytes) || ! $disk->put($tmp.'/signature', $signature."\n")) {
                throw new RuntimeException('Bundle installer storage failed');
            }

            if (@rename($disk->path($tmp), $disk->path($directory))) {
                return true;
            }
            if (! $disk->exists($directory.'/artifact')) {
                throw new RuntimeException('Bundle installer storage failed');
            }
            if (! hash_equals(hash('sha256', $bytes), hash_file('sha256', $disk->path($directory.'/artifact')))
                || trim((string) $disk->get($directory.'/signature')) !== $signature) {
                throw new ConflictHttpException('Bundle installer filename already bound');
            }

            return false;
        } finally {
            $disk->deleteDirectory($tmp);
        }
    }

    public static function matches(string $edition, string $file, int $size, string $sha256): bool
    {
        $disk = Storage::disk('local');
        $directory = self::directory($edition, $file);
        $path = $directory.'/artifact';

        return $disk->exists($path) && $disk->exists($directory.'/signature') && $disk->size($path) === $size
            && hash_equals($sha256, hash_file('sha256', $disk->path($path)));
    }
}
