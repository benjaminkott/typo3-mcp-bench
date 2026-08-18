<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Support;

use Symfony\Component\Filesystem\Filesystem;

/** Thin filesystem helpers shared by provisioning, sandboxing and storage. */
final class Fs
{
    private static ?Filesystem $fs = null;

    public static function filesystem(): Filesystem
    {
        return self::$fs ??= new Filesystem();
    }

    public static function ensureDirectory(string $dir): void
    {
        self::filesystem()->mkdir($dir, 0o775);
    }

    public static function remove(string ...$paths): void
    {
        self::filesystem()->remove($paths);
    }

    /** Recursive copy that overwrites; used to place skill sets into a workspace. */
    public static function mirror(string $source, string $destination): void
    {
        if (!is_dir($source)) {
            throw new BenchException(sprintf('cannot copy from %s: not a directory', $source));
        }
        self::ensureDirectory($destination);
        self::filesystem()->mirror($source, $destination, options: ['override' => true]);
    }

    public static function write(string $file, string $contents): void
    {
        self::ensureDirectory(\dirname($file));
        file_put_contents($file, $contents);
    }

    public static function read(string $file): string
    {
        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new BenchException(sprintf('cannot read %s', $file));
        }

        return $raw;
    }

    /** Turns an arbitrary label into something safe for a filename. */
    public static function slug(string $value): string
    {
        $slug = strtolower(preg_replace('/[^A-Za-z0-9._-]+/', '-', $value) ?? '');

        return trim($slug, '-') ?: 'unnamed';
    }
}
