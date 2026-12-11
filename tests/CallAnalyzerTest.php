<?php

namespace Quatrebarbes\Larchiclass\Tests;

use Orchestra\Testbench\TestCase;
use Quatrebarbes\Larchiclass\Analyzers\CallAnalyzer;
use Quatrebarbes\Larchiclass\Generators\PathUmlGenerator;
use Quatrebarbes\Larchiclass\LarchiServiceProvider;

/**
 * Exposes private state of CallAnalyzer for white-box unit testing.
 * We use reflection to inject data directly into indexes and call
 * the methods that operate on them, without touching the filesystem.
 */
class CallAnalyzerTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LarchiServiceProvider::class];
    }

    // -------------------------------------------------------------------------
    // Helpers — inject index state via reflection
    // -------------------------------------------------------------------------

    /**
     * Creates a CallAnalyzer instance with pre-populated indexes,
     * bypassing buildIndex() (which reads the filesystem).
     */
    private function makeAnalyzer(
        string $targetClass,
        string $targetMethod,
        array  $callIndex = [],
        array  $callIndexMeta = [],
        array  $parentIndex = [],
        array  $methodIndex = [],
        array  $inheritedLinks = [],
        array  $entryIndex = [],
    ): CallAnalyzer {
        $analyzer = CallAnalyzer::for($targetClass, $targetMethod);

        $ref = new \ReflectionClass($analyzer);

        $set = function (string $prop, mixed $value) use ($analyzer, $ref): void {
            $p = $ref->getProperty($prop);
            $p->setAccessible(true);
            $p->setValue($analyzer, $value);
        };

        $set('callIndex',     $callIndex);
        $set('callIndexMeta', $callIndexMeta);
        $set('parentIndex',   $parentIndex);
        $set('methodIndex',   $methodIndex);
        $set('inheritedLinks',$inheritedLinks);
        $set('entryIndex',    $entryIndex);
        // Mark as already indexed so buildIndex() is skipped
        $set('indexed', true);

        return $analyzer;
    }

    // -------------------------------------------------------------------------
    // paths()
    // -------------------------------------------------------------------------

    public function test_paths_returns_single_path_when_no_callers(): void
    {
        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'bar');

        $paths = $analyzer->paths();

        // No callers → single path containing only the target itself
        $this->assertCount(1, $paths);
        $this->assertSame(['App\\Services\\Foo::bar'], $paths[0]);
    }

    public function test_paths_returns_path_ordered_root_to_target(): void
    {
        $callIndex = [
            'App\\Services\\Foo::bar' => ['App\\Http\\Controllers\\Ctrl::store'],
        ];

        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'bar', $callIndex);

        $paths = $analyzer->paths();

        $this->assertCount(1, $paths);
        $this->assertSame(
            ['App\\Http\\Controllers\\Ctrl::store', 'App\\Services\\Foo::bar'],
            $paths[0]
        );
    }

    public function test_paths_returns_multiple_paths_for_multiple_callers(): void
    {
        $target    = 'App\\Services\\Foo::save';
        $callerA   = 'App\\Http\\Controllers\\CtrlA::store';
        $callerB   = 'App\\Http\\Controllers\\CtrlB::update';

        $callIndex = [
            $target => [$callerA, $callerB],
        ];

        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'save', $callIndex);

        $paths = $analyzer->paths();

        $this->assertCount(2, $paths);

        $roots = array_map(fn($p) => $p[0], $paths);
        $this->assertContains($callerA, $roots);
        $this->assertContains($callerB, $roots);
    }

    public function test_paths_detects_cycle_and_prefixes_node(): void
    {
        // A -> B -> A forms a cycle
        $callIndex = [
            'App\\A::foo' => ['App\\B::bar'],
            'App\\B::bar' => ['App\\A::foo'],  // cycle back to A
        ];

        $analyzer = $this->makeAnalyzer('App\\A', 'foo', $callIndex);

        $paths = $analyzer->paths();

        $this->assertNotEmpty($paths);
        $hasCycle = false;
        foreach ($paths as $path) {
            foreach ($path as $node) {
                if (str_starts_with($node, '[cycle]')) {
                    $hasCycle = true;
                }
            }
        }
        $this->assertTrue($hasCycle, 'A cycle should produce a [cycle] node');
    }

    public function test_paths_target_method_is_normalised_to_lowercase(): void
    {
        // Targeting 'MyMethod' (mixed case) should match 'mymethod' in index
        $target    = 'App\\Services\\Foo::mymethod';
        $caller    = 'App\\Http\\Controllers\\Ctrl::action';
        $callIndex = [$target => [$caller]];

        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'MyMethod', $callIndex);

        $paths = $analyzer->paths();

        $this->assertCount(1, $paths);
        $this->assertSame($caller, $paths[0][0]);
    }

    public function test_paths_leading_backslash_is_stripped_from_target_class(): void
    {
        $target    = 'App\\Services\\Foo::go';
        $caller    = 'App\\Http\\Ctrl::action';
        $callIndex = [$target => [$caller]];

        // Pass class with leading backslash
        $analyzer = $this->makeAnalyzer('\\App\\Services\\Foo', 'go', $callIndex);

        $paths = $analyzer->paths();

        $this->assertCount(1, $paths);
        $this->assertSame($caller, $paths[0][0]);
    }

    // -------------------------------------------------------------------------
    // callers()
    // -------------------------------------------------------------------------

    public function test_callers_returns_empty_array_when_no_callers(): void
    {
        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'bar');

        $this->assertSame([], $analyzer->callers());
    }

    public function test_callers_returns_metadata_for_each_call_site(): void
    {
        $target = 'App\\Services\\Foo::bar';
        $caller = 'App\\Http\\Controllers\\Ctrl::store';

        $callIndex = [$target => [$caller]];
        $meta = [
            $target => [
                $caller => [
                    ['caller' => $caller, 'file' => '/app/Ctrl.php', 'line' => 42],
                ],
            ],
        ];

        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'bar', $callIndex, $meta);

        $callers = $analyzer->callers();

        $this->assertCount(1, $callers);
        $this->assertSame($caller, $callers[0]['caller']);
        $this->assertSame('/app/Ctrl.php', $callers[0]['file']);
        $this->assertSame(42, $callers[0]['line']);
    }

    public function test_callers_returns_all_call_sites_for_same_caller(): void
    {
        $target = 'App\\Services\\Foo::bar';
        $caller = 'App\\Http\\Controllers\\Ctrl::store';

        $callIndex = [$target => [$caller]];
        $meta = [
            $target => [
                $caller => [
                    ['caller' => $caller, 'file' => '/app/Ctrl.php', 'line' => 10],
                    ['caller' => $caller, 'file' => '/app/Ctrl.php', 'line' => 20],
                ],
            ],
        ];

        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'bar', $callIndex, $meta);

        $this->assertCount(2, $analyzer->callers());
    }

    // -------------------------------------------------------------------------
    // inheritedLinks()
    // -------------------------------------------------------------------------

    public function test_inherited_links_returns_injected_links(): void
    {
        $links = [
            'App\\Child::method' => 'App\\Parent::method',
        ];

        $analyzer = $this->makeAnalyzer(
            'App\\Parent', 'method',
            inheritedLinks: $links
        );

        $this->assertSame($links, $analyzer->inheritedLinks());
    }

    public function test_inherited_links_returns_empty_array_by_default(): void
    {
        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'bar');

        $this->assertSame([], $analyzer->inheritedLinks());
    }

    // -------------------------------------------------------------------------
    // entryPoints()
    // -------------------------------------------------------------------------

    public function test_entry_points_returns_empty_when_no_http_or_cli_roots(): void
    {
        // Path starts with a plain class call, not an entry point node
        $callIndex = [
            'App\\Services\\Foo::bar' => ['App\\Http\\Controllers\\Ctrl::index'],
        ];

        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'bar', $callIndex);

        // entryPoints() only extracts HTTP:: / CLI:: root nodes
        $this->assertSame([], $analyzer->entryPoints());
    }

    public function test_entry_points_extracts_labels_from_http_root_nodes(): void
    {
        $target  = 'App\\Services\\Foo::bar';
        $httpCtrl = 'App\\Http\\Controllers\\Ctrl::index';
        $httpLabel = 'HTTP::GET /api/foo';

        $callIndex = [
            $target   => [$httpCtrl],
            $httpCtrl => [$httpLabel],
        ];

        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'bar', $callIndex);

        $entryPoints = $analyzer->entryPoints();

        $this->assertContains('HTTP GET /api/foo', $entryPoints);
    }

    public function test_entry_points_deduplicates_identical_labels(): void
    {
        $target    = 'App\\Services\\Foo::bar';
        $httpLabel = 'HTTP::GET /api/foo';

        // Two paths both arrive through the same entry point
        $callIndex = [
            $target   => ['App\\Ctrl1::action', 'App\\Ctrl2::action'],
            'App\\Ctrl1::action' => [$httpLabel],
            'App\\Ctrl2::action' => [$httpLabel],
        ];

        $analyzer = $this->makeAnalyzer('App\\Services\\Foo', 'bar', $callIndex);

        $entryPoints = $analyzer->entryPoints();

        $this->assertCount(1, array_filter($entryPoints, fn($ep) => $ep === 'HTTP GET /api/foo'));
    }

    // -------------------------------------------------------------------------
    // withinNamespace()
    // -------------------------------------------------------------------------

    public function test_within_namespace_returns_new_instance(): void
    {
        $analyzer = CallAnalyzer::for('App\\Services\\Foo', 'bar');
        $filtered = $analyzer->withinNamespace('App\\Http');

        $this->assertNotSame($analyzer, $filtered);
    }

    // -------------------------------------------------------------------------
    // Integration: PathUmlGenerator + CallAnalyzer output
    // -------------------------------------------------------------------------

    public function test_path_uml_generator_renders_full_call_chain(): void
    {
        $root   = 'HTTP::GET /api/users';
        $ctrl   = 'App\\Http\\Controllers\\UserController::index';
        $svc    = 'App\\Services\\UserService::all';

        $paths = [[$root, $ctrl, $svc]];

        $output = PathUmlGenerator::from($paths)
            ->withTarget($svc)
            ->render();

        $this->assertStringContainsString('@startuml', $output);
        $this->assertStringContainsString('@enduml', $output);
        $this->assertStringContainsString('<<HTTP>>', $output);
        $this->assertStringContainsString('<<target>>', $output);
        $this->assertStringContainsString('-->', $output);
    }

    public function test_path_uml_generator_marks_inherited_edge_as_dotted(): void
    {
        $child  = 'App\\Http\\Controllers\\ChildController::index';
        $parent = 'App\\Http\\Controllers\\BaseController::index';

        $paths = [[$child, $parent]];

        $output = PathUmlGenerator::from($paths)
            ->withInheritedLinks([$child => $parent])
            ->render();

        $this->assertStringContainsString('-[dotted]-|>', $output);
        $this->assertStringNotContainsString('-->', $output);
    }
}
