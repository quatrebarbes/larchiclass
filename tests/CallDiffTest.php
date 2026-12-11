<?php

namespace Quatrebarbes\Larchiclass\Tests;

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\TestCase;
use Quatrebarbes\Larchiclass\Analyzers\CallDiffAnalyzer;
use Quatrebarbes\Larchiclass\Analyzers\MethodChangeAnalyzer;
use Quatrebarbes\Larchiclass\LarchiServiceProvider;
use Quatrebarbes\Larchiclass\Sources\DiskSourceReader;
use Quatrebarbes\Larchiclass\Sources\GitSourceReader;

/** End-to-end: a git repository with a base commit and a modified working copy. */
class CallDiffTest extends TestCase
{
    private GitRepository $repo;
    private string $base;

    private const COMPOSER = '{"autoload":{"psr-4":{"App\\\\":"app/"}},"autoload-dev":{"psr-4":{"Tests\\\\":"tests/"}}}';
    private const ROUTES   = "<?php\nuse App\\X;\nRoute::get('/x', [X::class, 'x']);\n";

    protected function getPackageProviders($app): array
    {
        return [LarchiServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new GitRepository();
        $this->repo->write([
            'composer.json'  => self::COMPOSER,
            'routes/web.php' => self::ROUTES,
            'app/All.php'    => <<<'PHP'
                <?php
                namespace App;
                class Svc { public function old() {} public function same() { return 1; } }
                class A { public function a(Svc $s) { $s->same(); } }
                class X { public function x(A $a) { $a->a(); } }
                class Ctrl { public function index(Svc $s) { $s->old(); } }
                PHP,
        ]);
        $this->base = $this->repo->commit('base');
        $this->repo->write([
            'app/All.php' => <<<'PHP'
                <?php
                namespace App;
                class Svc {
                    public function target() {}
                    /** A comment only: not an update */
                    public function same()
                    {
                        return 1;
                    }
                }
                class A { public function a(Svc $s) { $s->same(); $s->target(); $s->undefinedMagic(); } }
                class X { public function x(A $a) { $a->a(); } }
                class Ctrl { public function index(Svc $s) { return 1; } }
                PHP,
            'tests/SvcTest.php' => <<<'PHP'
                <?php
                namespace Tests;
                use App\Svc;
                class SvcTest { public function test_target(Svc $s) { $s->target(); } }
                PHP,
        ]);
        $this->app->setBasePath($this->repo->path);
    }

    private function baseReader(): GitSourceReader
    {
        return (new GitSourceReader($this->base))->withoutAutoloadDev();
    }

    private function headReader(): DiskSourceReader
    {
        return (new DiskSourceReader())->withoutAutoloadDev();
    }

    protected function tearDown(): void
    {
        $this->repo->cleanup();
        parent::tearDown();
    }

    public function test_method_changes_ignore_formatting_and_comments(): void
    {
        $changes = MethodChangeAnalyzer::compare($this->baseReader(), $this->headReader());

        $this->assertSame(['App\Svc::target'], $changes['created']);
        $this->assertSame(['App\A::a', 'App\Ctrl::index'], $changes['updated']);
        $this->assertSame(['App\Svc::old'], $changes['deleted']);
    }

    public function test_edge_statuses_are_checked_against_the_whole_other_graph(): void
    {
        $diff = CallDiffAnalyzer::between($this->baseReader(), $this->headReader())->analyze();

        $this->assertSame([
            'App\Svc::target' => 'created',
            'App\A::a'        => 'updated',
            'App\Ctrl::index' => 'updated',
            'App\Svc::old'    => 'deleted',
        ], $diff['nodeStatuses']);

        $edges = $diff['edgeStatuses'];
        ksort($edges);
        $this->assertSame([
            'App\A::a -> App\Svc::same'      => 'identical', // downstream of an updated method
            'App\A::a -> App\Svc::target'    => 'created',
            'App\Ctrl::index -> App\Svc::old' => 'deleted',
            // Already there in base: reachable from a new call, but not new itself
            'App\X::x -> App\A::a'            => 'identical',
            'HTTP::GET /x -> App\X::x'        => 'identical',
        ], $edges);
    }

    public function test_command_writes_a_colored_diagram(): void
    {
        $output = $this->repo->path . '/diff.puml';

        $this->assertSame(0, Artisan::call('larchi:diff', [
            '--base' => $this->base, '--output' => $output, '--title' => "My MR\ntitle", '--format' => 'plantuml',
        ]));

        $uml = file_get_contents($output);
        $this->assertStringContainsString('title My MR title', $uml);
        $this->assertStringContainsString('package "App" {', $uml);
        $this->assertStringContainsString('  package "Svc" {', $uml);
        $this->assertStringContainsString('as App_Svc_target<<created>>', $uml);
        $this->assertStringContainsString('as App_Svc_old<<deleted>>', $uml);
        $this->assertStringContainsString('App_A_a -[#2D9E4F]-> App_Svc_target', $uml);
        $this->assertStringContainsString('App_Ctrl_index -[#E63946]-> App_Svc_old', $uml);
        $this->assertStringContainsString('App_X_x -[#6C757D]-> App_A_a', $uml);
        $this->assertStringContainsString('legend right', $uml);
        $this->assertStringNotContainsString('SvcTest', $uml); // autoload-dev ignored
    }

    public function test_command_writes_mermaid_by_default(): void
    {
        $this->assertSame(0, Artisan::call('larchi:diff', ['--base' => $this->base, '--title' => 'My "MR"']));

        $mermaid = file_get_contents('larchi-diff.mmd');
        unlink('larchi-diff.mmd');
        $this->assertStringStartsWith("---\ntitle: \"My \\\"MR\\\"\"\n---\nflowchart LR\n", $mermaid);
        $this->assertStringContainsString('subgraph sg0["App"]', $mermaid);
        $this->assertStringContainsString('n_App_Svc_target["target"]:::created', $mermaid);
        $this->assertStringContainsString('n_App_Svc_old["old"]:::deleted', $mermaid);
        $this->assertStringContainsString('n_App_A_a --> n_App_Svc_target', $mermaid);
        $this->assertMatchesRegularExpression('/linkStyle [\d,]+ stroke:#2D9E4F/', $mermaid);
        $this->assertMatchesRegularExpression('/linkStyle [\d,]+ stroke:#E63946/', $mermaid);
        $this->assertStringContainsString('legend_created["created"]:::created', $mermaid);
        $this->assertStringContainsString('style sg0 fill:#FAFAFA,stroke:#BBBBBB', $mermaid);
        $this->assertStringContainsString('style legend fill:#FAFAFA,stroke:#BBBBBB', $mermaid);
    }

    public function test_svg_export_reports_a_missing_renderer(): void
    {
        // A PATH with git only: no mmdc
        $bin = $this->repo->path . '/bin';
        mkdir($bin);
        symlink(trim(shell_exec('command -v git')), "{$bin}/git");
        $path = getenv('PATH');
        putenv("PATH={$bin}");
        try {
            $code = Artisan::call('larchi:diff', ['--base' => $this->base, '--output' => $this->repo->path . '/d.mmd', '--svg' => true]);
        } finally {
            putenv("PATH={$path}");
        }
        $this->assertSame(1, $code);
        $this->assertStringContainsString('mmdc', Artisan::output());
        $this->assertFileDoesNotExist($this->repo->path . '/d.svg');
    }

    public function test_unknown_format_is_rejected(): void
    {
        $this->assertSame(1, Artisan::call('larchi:diff', ['--base' => $this->base, '--format' => 'dot']));
    }

    public function test_empty_diff_still_writes_a_diagram(): void
    {
        $output = $this->repo->path . '/diff.puml';

        $this->assertSame(0, Artisan::call('larchi:diff', [
            '--base' => $this->base, '--head' => $this->base, '--output' => $output,
        ]));
        $this->assertStringContainsString('No PHP method changed', file_get_contents($output));
    }

    public function test_base_is_required_and_must_exist(): void
    {
        $this->assertSame(1, Artisan::call('larchi:diff'));
        $this->assertSame(1, Artisan::call('larchi:diff', ['--base' => 'nope']));
        $output = Artisan::output(); // fetching it clears the buffer
        $this->assertStringContainsString('shallow', $output);
        $this->assertStringContainsString('git: fatal', $output);
        $this->assertSame(1, Artisan::call('larchi:diff', ['--base' => '--output=/tmp/x']));
    }
}
