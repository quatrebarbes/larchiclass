<?php

namespace Quatrebarbes\Larchiclass\Tests;

use Orchestra\Testbench\TestCase;
use Quatrebarbes\Larchiclass\Analyzers\CallAnalyzer;
use Quatrebarbes\Larchiclass\Sources\DiskSourceReader;
use Quatrebarbes\Larchiclass\Sources\GitSourceReader;

/** The git reader must see exactly what the disk reader sees, in a monorepo subdirectory too. */
class GitSourceReaderTest extends TestCase
{
    private GitRepository $repo;
    private string $root;
    private string $sha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new GitRepository();
        $this->repo->copy(__DIR__ . '/Fixtures/CallGraph', 'project');
        // Binary-ish content and a symlink: the cat-file framing and the blob filter must hold
        $this->repo->write(['project/app/Raw.php' => "<?php\n/* \0\r\n" . str_repeat("x\n", 5000) . "*/\n"]);
        symlink('All.php', $this->repo->path . '/project/app/Link.php');
        $this->sha  = $this->repo->commit();
        $this->root = $this->repo->path . '/project';
        unlink($this->root . '/app/Link.php');
    }

    protected function tearDown(): void
    {
        $this->repo->cleanup();
        parent::tearDown();
    }

    public function test_reads_same_files_and_contents_as_disk(): void
    {
        $disk = new DiskSourceReader($this->root);
        $git  = new GitSourceReader($this->sha, $this->root);

        $this->assertSame(['app/All.php', 'app/Raw.php'], $git->phpFiles('app'));
        $this->assertSame($disk->phpFiles('app'), $git->phpFiles('app'));
        $this->assertSame($disk->sourceFiles(), $git->sourceFiles());
        foreach ([...$disk->sourceFiles(), 'composer.json', 'routes/web.php', 'app/Raw.php'] as $file) {
            $this->assertSame($disk->read($file), $git->read($file), $file);
        }
        $this->assertFalse($git->exists('app/Link.php'));
        $this->assertFalse($git->canAutoload());
    }

    public function test_call_paths_are_identical_through_git(): void
    {
        foreach (['App\A::foo', 'App\EloquentRepo::save', 'App\LeafImpl::handle', 'App\T::bar'] as $target) {
            [$class, $method] = explode('::', $target);
            $this->assertSame(
                CallAnalyzer::for($class, $method)->using(new DiskSourceReader($this->root))->paths(),
                CallAnalyzer::for($class, $method)->using(new GitSourceReader($this->sha, $this->root))->paths(),
                $target,
            );
        }
    }

    public function test_retarget_reuses_the_index(): void
    {
        $analyzer = CallAnalyzer::for('', '')->using(new DiskSourceReader($this->root));

        $this->assertSame(
            CallAnalyzer::for('App\A', 'foo')->using(new DiskSourceReader($this->root))->paths(),
            $analyzer->retarget('App\A', 'foo')->paths(),
        );
        $this->assertTrue($analyzer->hasCall('App\Callers::viaa', 'App\A::foo'));
        $this->assertFalse($analyzer->hasCall('App\A::foo', 'App\Callers::viaa'));
    }

    public function test_unknown_ref_is_rejected(): void
    {
        $this->expectExceptionMessage('Unknown git ref [nope]');
        new GitSourceReader('nope', $this->root);
    }

    public function test_option_like_ref_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new GitSourceReader('--output=/tmp/x', $this->root);
    }
}
