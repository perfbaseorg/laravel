<?php

namespace Perfbase\Laravel\Support;

use Composer\InstalledVersions;
use Throwable;

/**
 * The release of this package that Composer installed, such as `1.8.0`.
 *
 * Composer knows it, so no release has to carry its own number.
 */
final class PackageVersion
{
    private const PACKAGE = 'perfbase/laravel';
    private const UNKNOWN = 'unknown';

    public static function current(): string
    {
        return self::of(self::PACKAGE);
    }

    public static function of(string $package): string
    {
        try {
            if (!class_exists(InstalledVersions::class)) {
                return self::UNKNOWN;
            }

            $version = (string) InstalledVersions::getPrettyVersion($package);
        } catch (Throwable $e) {
            return self::UNKNOWN;
        }

        $version = (string) preg_replace('/^v(?=\d)/', '', $version);

        return $version !== '' ? $version : self::UNKNOWN;
    }
}
