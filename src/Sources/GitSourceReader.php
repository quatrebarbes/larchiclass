<?php

namespace Quatrebarbes\Larchiclass\Sources;

/**
 * Sources of a git commit, read straight from the object database:
 * no checkout, no temporary directory.
 *
 * The project root may be a subdirectory of the repository (monorepo):
 * paths stay relative to that root.
 */
class GitSourceReader extends SourceReader
{
    private readonly string $root;
    private readonly string $sha;
    private readonly string $prefix;

    /** @var array<string, true>|null path => true, regular files only */
    private ?array $files = null;

    /** @var resource|null */
    private $process = null;
    /** @var array<int, resource> */
    private array $pipes = [];

    public function __construct(string $ref, ?string $root = null)
    {
        $this->root = rtrim($root ?? base_path(), '/');

        if ($ref === '' || str_starts_with($ref, '-')) {
            throw new \InvalidArgumentException("Invalid git ref [{$ref}].");
        }

        $sha = $this->git(['rev-parse', '--verify', $ref . '^{commit}'], error: $error);
        if ($sha === null) {
            throw new \RuntimeException(
                "Unknown git ref [{$ref}]. In CI, the clone may be too shallow: fetch it first (e.g. GIT_DEPTH: 0)."
                . ($error !== '' ? "\ngit: {$error}" : '')
            );
        }
        $this->sha    = $sha;
        $this->prefix = $this->git(['rev-parse', '--show-prefix']) ?? '';
    }

    public function __destruct()
    {
        if ($this->process !== null) {
            fclose($this->pipes[0]);
            fclose($this->pipes[1]);
            proc_close($this->process);
        }
    }

    public function sha(): string
    {
        return $this->sha;
    }

    public function exists(string $path): bool
    {
        return isset($this->files()[self::normalize($path)]);
    }

    public function read(string $path): string
    {
        $path = self::normalize($path);
        if (!$this->exists($path)) {
            throw new \RuntimeException("Cannot read [{$path}] at {$this->sha}.");
        }

        // One long-lived `git cat-file --batch` for every read: one process, not one per file
        if ($this->process === null) {
            $this->process = proc_open(
                ['git', '-C', $this->root, 'cat-file', '--batch'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
                $this->pipes,
            );
            if (!is_resource($this->process)) {
                throw new \RuntimeException('Cannot run git cat-file.');
            }
        }

        fwrite($this->pipes[0], "{$this->sha}:{$this->prefix}{$path}\n");
        fflush($this->pipes[0]);

        // Answer: "<sha> blob <size>\n<content>\n", or "<object> missing\n"
        $header = fgets($this->pipes[1]);
        if ($header === false || !preg_match('/^[0-9a-f]+ blob (\d+)$/', rtrim($header, "\n"), $m)) {
            throw new \RuntimeException("Cannot read [{$path}] at {$this->sha}: " . trim((string) $header));
        }

        $content = $this->readExactly((int) $m[1] + 1); // + trailing "\n"
        return substr($content, 0, -1);
    }

    public function phpFiles(string $dir): array
    {
        $dir   = self::normalize($dir);
        $files = [];
        foreach (array_keys($this->files()) as $file) {
            if (($dir === '' || str_starts_with($file, $dir . '/')) && str_ends_with($file, '.php')) {
                $files[] = $file;
            }
        }
        sort($files);

        return $files;
    }

    public function canAutoload(): bool
    {
        return false;
    }

    /** @return array<string, true> */
    private function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }

        // Run from the root: ls-tree lists only that subtree, with paths relative to it
        $output = $this->git(['ls-tree', '-r', '-z', $this->sha], trim: false) ?? '';

        $this->files = [];
        foreach (explode("\0", $output) as $entry) {
            // "<mode> <type> <object>\t<path>"; symlinks (120000) and submodules are skipped
            if (preg_match('/^(100644|100755) blob [0-9a-f]+\t(.+)$/s', $entry, $m)) {
                $this->files[$m[2]] = true;
            }
        }

        return $this->files;
    }

    private function readExactly(int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($this->pipes[1], $length - strlen($buffer));
            if ($chunk === false || ($chunk === '' && feof($this->pipes[1]))) {
                throw new \RuntimeException('Unexpected end of git cat-file output.');
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /**
     * @param list<string> $args
     * @param string|null  $error git's stderr (e.g. "dubious ownership", "not a git repository")
     */
    private function git(array $args, bool $trim = true, ?string &$error = null): ?string
    {
        $error = '';
        $stderr = tmpfile(); // a file, not a pipe: no deadlock when both outputs are large
        $process = @proc_open(
            ['git', '-C', $this->root, ...$args],
            [1 => ['pipe', 'w'], 2 => $stderr],
            $pipes,
        );
        if (!is_resource($process)) {
            $error = 'git not found';
            return null;
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        rewind($stderr);
        $error = trim((string) stream_get_contents($stderr));
        fclose($stderr);

        if (proc_close($process) !== 0) {
            return null;
        }
        return $trim ? trim($output) : $output;
    }
}
