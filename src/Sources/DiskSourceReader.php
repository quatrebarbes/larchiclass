<?php

namespace Quatrebarbes\Larchiclass\Sources;

/** Sources of a directory on disk (the working copy by default). */
class DiskSourceReader extends SourceReader
{
    private readonly string $root;

    public function __construct(?string $root = null)
    {
        $this->root = rtrim($root ?? base_path(), '/');
    }

    public function exists(string $path): bool
    {
        return is_file($this->absolute($path));
    }

    public function read(string $path): string
    {
        $content = @file_get_contents($this->absolute($path));
        if ($content === false) {
            throw new \RuntimeException("Cannot read [{$path}].");
        }
        return $content;
    }

    public function phpFiles(string $dir): array
    {
        $absolute = $this->absolute($dir);
        if (!is_dir($absolute)) {
            return [];
        }

        $files    = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = ltrim(substr($file->getPathname(), strlen($this->root)), '/');
            }
        }
        sort($files);

        return $files;
    }

    public function canAutoload(): bool
    {
        return realpath($this->root) === realpath(base_path());
    }

    private function absolute(string $path): string
    {
        $path = self::normalize($path);
        return $path === '' ? $this->root : $this->root . '/' . $path;
    }
}
