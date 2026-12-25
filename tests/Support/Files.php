<?php

namespace CasSystem\LaravelClient\Tests\Support;

final class Files
{
    public static function makeTempDir(string $name): string
    {
        $dir = realpath(sys_get_temp_dir()) . '/' . $name . '-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        return $dir;
    }

    /**
     * Every file below $dir: relative path => contents.
     */
    public static function read(string $dir): array
    {
        $files = [];

        foreach (self::walk($dir) as $file) {
            if ($file->isFile()) {
                $files[substr($file->getPathname(), strlen($dir) + 1)] = file_get_contents($file->getPathname());
            }
        }

        ksort($files);

        return $files;
    }

    public static function remove(string $dir)
    {
        foreach (self::walk($dir) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($dir);
    }

    private static function walk(string $dir)
    {
        return new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
    }
}
