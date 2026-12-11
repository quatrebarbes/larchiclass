<?php

namespace Quatrebarbes\Larchiclass\Sources;

/**
 * Read access to a project's source files, wherever they live (disk, git ref...).
 * Every path is relative to the project root, with "/" separators.
 */
abstract class SourceReader
{
    private bool $autoloadDev = true;

    /** Ignore composer's autoload-dev section (tests...). Mutates: no clone of a live git process. */
    public function withoutAutoloadDev(): static
    {
        $this->autoloadDev = false;
        return $this;
    }

    abstract public function exists(string $path): bool;

    abstract public function read(string $path): string;

    /**
     * Every .php file under $dir, recursively ('' = whole project).
     *
     * @return list<string>
     */
    abstract public function phpFiles(string $dir): array;

    /** Whether the running autoloader sees these sources (reflection allowed). */
    abstract public function canAutoload(): bool;

    /**
     * Source directories declared in composer.json (psr-4, psr-0, classmap),
     * optionally restricted to the namespaces overlapping $namespaceFilter.
     *
     * @return list<string>
     */
    public function sourceDirs(?string $namespaceFilter = null): array
    {
        $json = $this->composer();
        $dirs = [];

        foreach ($this->autoloadDev ? ['autoload', 'autoload-dev'] : ['autoload'] as $section) {
            foreach (['psr-4', 'psr-0'] as $standard) {
                foreach ($json[$section][$standard] ?? [] as $ns => $paths) {
                    if ($namespaceFilter !== null) {
                        $ns = rtrim($ns, '\\');
                        if (!str_starts_with($namespaceFilter, $ns) && !str_starts_with($ns, $namespaceFilter)) {
                            continue;
                        }
                    }
                    foreach ((array) $paths as $path) {
                        $dirs[] = self::normalize($path);
                    }
                }
            }
            foreach ($json[$section]['classmap'] ?? [] as $path) {
                $dirs[] = self::normalize($path);
            }
        }

        return $dirs;
    }

    /** Every .php file of the composer source directories, without duplicates. */
    public function sourceFiles(?string $namespaceFilter = null): array
    {
        $files = [];
        foreach ($this->sourceDirs($namespaceFilter) as $dir) {
            foreach ($this->phpFiles($dir) as $file) {
                $files[$file] = true;
            }
        }
        return array_keys($files);
    }

    /** Source file of a FQCN, from the PSR-4 mappings (heuristic, no autoloader). */
    public function fileForClass(string $fqcn): ?string
    {
        $json = $this->composer();

        foreach (['autoload', 'autoload-dev'] as $section) {
            foreach ($json[$section]['psr-4'] ?? [] as $ns => $paths) {
                $ns = rtrim($ns, '\\') . '\\';
                if (!str_starts_with($fqcn . '\\', $ns)) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($fqcn, strlen($ns)));
                foreach ((array) $paths as $path) {
                    $candidate = ltrim(self::normalize($path) . '/' . $relative . '.php', '/');
                    if ($this->exists($candidate)) {
                        return $candidate;
                    }
                }
            }
        }

        return null;
    }

    private ?array $composer = null;

    private function composer(): array
    {
        return $this->composer ??= $this->exists('composer.json')
            ? (json_decode($this->read('composer.json'), true) ?: [])
            : [];
    }

    /** "./app/" -> "app", "" -> "" */
    protected static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $path = preg_replace('#^(\./)+#', '', $path);
        return trim($path, '/');
    }
}
