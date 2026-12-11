<?php

namespace Quatrebarbes\Larchiclass\Tests;

/** Throwaway git repository for tests, removed by cleanup(). */
class GitRepository
{
    public readonly string $path;

    public function __construct()
    {
        $this->path = sys_get_temp_dir() . '/larchi-' . bin2hex(random_bytes(6));
        mkdir($this->path);
        $this->git('init', '-q');
    }

    /** @param array<string, string> $files path => content */
    public function write(array $files): void
    {
        foreach ($files as $file => $content) {
            @mkdir(dirname("{$this->path}/{$file}"), 0777, true);
            file_put_contents("{$this->path}/{$file}", $content);
        }
    }

    public function copy(string $from, string $to): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $this->write([$to . '/' . substr($file->getPathname(), strlen($from) + 1) => file_get_contents($file->getPathname())]);
        }
    }

    /** Commits everything, returns the commit SHA. */
    public function commit(string $message = 'commit'): string
    {
        $this->git('add', '-A');
        $this->git('-c', 'user.name=test', '-c', 'user.email=test@example.com', 'commit', '-q', '-m', $message);
        return trim($this->git('rev-parse', 'HEAD'));
    }

    public function git(string ...$args): string
    {
        $command = implode(' ', array_map('escapeshellarg', ['git', '-C', $this->path, ...$args]));
        exec($command . ' 2>&1', $output, $code);
        if ($code !== 0) {
            throw new \RuntimeException("{$command}: " . implode("\n", $output));
        }
        return implode("\n", $output);
    }

    public function cleanup(): void
    {
        exec('rm -rf ' . escapeshellarg($this->path));
    }
}
