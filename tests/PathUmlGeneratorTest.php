<?php

namespace Quatrebarbes\Larchiclass\Tests;

use Orchestra\Testbench\TestCase;
use Quatrebarbes\Larchiclass\Analyzers\CallAnalyzer;
use Quatrebarbes\Larchiclass\Generators\PathUmlGenerator;
use Quatrebarbes\Larchiclass\LarchiServiceProvider;

// ---------------------------------------------------------------------------
// PathUmlGenerator Tests
// ---------------------------------------------------------------------------

class PathUmlGeneratorTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LarchiServiceProvider::class];
    }

    // -------------------------------------------------------------------------
    // Envelope
    // -------------------------------------------------------------------------

    public function test_render_wraps_output_in_plantuml_tags(): void
    {
        $output = PathUmlGenerator::from([[]])->render();

        $this->assertStringStartsWith('@startuml', $output);
        $this->assertStringEndsWith('@enduml', trim($output));
    }

    public function test_render_empty_paths_produces_valid_skeleton(): void
    {
        $output = PathUmlGenerator::from([])->render();

        $this->assertStringContainsString('@startuml', $output);
        $this->assertStringContainsString('@enduml', $output);
        $this->assertStringContainsString('left to right direction', $output);
    }

    // -------------------------------------------------------------------------
    // Node declaration
    // -------------------------------------------------------------------------

    public function test_render_declares_all_nodes_from_paths(): void
    {
        $paths = [
            ['App\\Http\\Controllers\\UserController::index', 'App\\Services\\UserService::all'],
        ];

        $output = PathUmlGenerator::from($paths)->render();

        $this->assertStringContainsString('rectangle', $output);
        // Both nodes must appear as rectangle declarations
        $this->assertStringContainsString('index', $output);
        $this->assertStringContainsString('all', $output);
    }

    public function test_render_deduplicates_nodes_shared_across_paths(): void
    {
        $sharedNode = 'App\\Services\\UserService::save';
        $paths = [
            ['App\\Http\\Controllers\\UserController::store', $sharedNode],
            ['App\\Http\\Controllers\\UserController::update', $sharedNode],
        ];

        $output = PathUmlGenerator::from($paths)->render();

        // The shared node alias must appear exactly once as a rectangle declaration
        $alias = preg_replace('/[^a-zA-Z0-9_]/', '_', $sharedNode);
        $alias = preg_replace('/_+/', '_', $alias);
        $alias = trim($alias, '_');

        $declarationCount = substr_count($output, "as {$alias}");
        $this->assertSame(1, $declarationCount, 'Shared node should be declared only once');
    }

    // -------------------------------------------------------------------------
    // Labels
    // -------------------------------------------------------------------------

    public function test_label_uses_method_name_only_for_fqcn_nodes(): void
    {
        $paths = [['App\\Services\\OrderService::create']];

        $output = PathUmlGenerator::from($paths)->render();

        // The label in the rectangle should be just "create", not the full FQCN
        $this->assertMatchesRegularExpression('/"create"/', $output);
    }

    public function test_label_uses_function_name_for_free_functions(): void
    {
        $paths = [['App\\Helpers\\myHelperFunc()']];

        $output = PathUmlGenerator::from($paths)->render();

        $this->assertStringContainsString('myHelperFunc()', $output);
    }

    public function test_label_returns_raw_node_for_entry_points(): void
    {
        $paths = [['HTTP::GET /api/users']];

        $output = PathUmlGenerator::from($paths)->render();

        // The HTTP entry point label should appear verbatim
        $this->assertStringContainsString('GET /api/users', $output);
    }

    // -------------------------------------------------------------------------
    // Stereotypes
    // -------------------------------------------------------------------------

    public function test_stereotype_target_applied_when_target_set(): void
    {
        $paths = [['App\\Services\\Mailer::send']];

        $output = PathUmlGenerator::from($paths)
            ->withTarget('App\\Services\\Mailer::send')
            ->render();

        $this->assertStringContainsString('<<target>>', $output);
    }

    public function test_stereotype_target_is_case_insensitive(): void
    {
        $paths = [['App\\Services\\Mailer::send']];

        $output = PathUmlGenerator::from($paths)
            ->withTarget('app\\services\\mailer::SEND')
            ->render();

        $this->assertStringContainsString('<<target>>', $output);
    }

    public function test_stereotype_http_applied_to_http_entry_points(): void
    {
        $paths = [['HTTP::GET /api/users']];

        $output = PathUmlGenerator::from($paths)->render();

        $this->assertStringContainsString('<<HTTP>>', $output);
    }

    public function test_stereotype_cli_applied_to_cli_entry_points(): void
    {
        $paths = [['CLI::users:import']];

        $output = PathUmlGenerator::from($paths)->render();

        $this->assertStringContainsString('<<CLI>>', $output);
    }

    public function test_stereotype_cycle_applied_to_cycle_nodes(): void
    {
        $paths = [['[cycle] App\\Services\\Foo::bar']];

        $output = PathUmlGenerator::from($paths)->render();

        $this->assertStringContainsString('<<inherited>>', $output);
    }

    public function test_no_stereotype_for_regular_nodes(): void
    {
        $paths = [['App\\Services\\Foo::bar']];

        $output = PathUmlGenerator::from($paths)
            ->withTarget('App\\Other\\Class::method')
            ->render();

        // Should NOT contain any stereotype for this plain node
        $alias = 'App_Services_Foo_bar';
        $this->assertMatchesRegularExpression("/rectangle \"bar\" as {$alias}(?!<<)/", $output);
    }

    // -------------------------------------------------------------------------
    // Edges
    // -------------------------------------------------------------------------

    public function test_render_generates_arrow_between_consecutive_nodes(): void
    {
        $paths = [
            ['App\\Http\\Controllers\\UserController::index', 'App\\Services\\UserService::all'],
        ];

        $output = PathUmlGenerator::from($paths)->render();

        $this->assertStringContainsString('-->', $output);
    }

    public function test_render_uses_dotted_arrow_for_inherited_edges(): void
    {
        $child  = 'App\\Http\\Controllers\\ChildController::index';
        $parent = 'App\\Http\\Controllers\\BaseController::index';

        $paths = [[$child, $parent]];

        $output = PathUmlGenerator::from($paths)
            ->withInheritedLinks([$child => $parent])
            ->render();

        $this->assertStringContainsString('-[dotted]-|>', $output);
    }

    public function test_render_deduplicates_edges(): void
    {
        $a = 'App\\Services\\A::foo';
        $b = 'App\\Services\\B::bar';

        // Same edge appears in two paths
        $paths = [[$a, $b], [$a, $b]];

        $output = PathUmlGenerator::from($paths)->render();

        // Count occurrences of the arrow (should be exactly 1)
        $this->assertSame(1, substr_count($output, '-->'));
    }

    // -------------------------------------------------------------------------
    // Immutability (fluent API clones)
    // -------------------------------------------------------------------------

    public function test_with_target_does_not_mutate_original(): void
    {
        $original = PathUmlGenerator::from([['App\\Foo::bar']]);
        $modified = $original->withTarget('App\\Foo::bar');

        $originalOutput = $original->render();
        $modifiedOutput = $modified->render();

        $this->assertStringNotContainsString('App_Foo_bar<<target>>', $originalOutput);
        $this->assertStringContainsString('App_Foo_bar<<target>>', $modifiedOutput);
    }

    public function test_with_inherited_links_does_not_mutate_original(): void
    {
        $child  = 'App\\Child::method';
        $parent = 'App\\Parent::method';
        $paths  = [[$child, $parent]];

        $original = PathUmlGenerator::from($paths);
        $modified = $original->withInheritedLinks([$child => $parent]);

        $this->assertStringNotContainsString('-[dotted]-|>', $original->render());
        $this->assertStringContainsString('-[dotted]-|>', $modified->render());
    }

    // -------------------------------------------------------------------------
    // Alias sanitisation
    // -------------------------------------------------------------------------

    public function test_alias_strips_non_alphanumeric_characters(): void
    {
        // Nodes with special chars should produce clean aliases (no spaces, slashes, etc.)
        $paths = [['HTTP::GET /api/v1/users']];

        $output = PathUmlGenerator::from($paths)->render();

        // The output should not contain raw slashes or spaces inside the "as XXX" token
        preg_match_all('/as (\S+)/', $output, $matches);
        foreach ($matches[1] as $alias) {
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_]+<<HTTP>>$/', $alias,
                "Alias '{$alias}' should only contain alphanumeric characters and underscores");
        }
    }

    // -------------------------------------------------------------------------
    // Skinparam / style lines
    // -------------------------------------------------------------------------

    public function test_render_includes_skinparam_block(): void
    {
        $output = PathUmlGenerator::from([[]])->render();

        $this->assertStringContainsString('skinparam', $output);
        $this->assertStringContainsString('BackgroundColor<<target>>', $output);
        $this->assertStringContainsString('BackgroundColor<<HTTP>>', $output);
        $this->assertStringContainsString('BackgroundColor<<CLI>>', $output);
    }

    public function test_shared_namespaces_become_one_level_and_chains_merge(): void
    {
        $output = PathUmlGenerator::from([
            ['HTTP::GET /x', 'App\Http\Controllers\Ctrl::index', 'App\Domain\Svc::run'],
        ])->render();

        $this->assertStringContainsString(implode("\n", [
            'package "App" {',
            '  package "Http/Controllers" {',
            '    package "Ctrl" {',
            '      rectangle "index" as App_Http_Controllers_Ctrl_index',
            '    }',
            '  }',
            '  package "Domain" {',
            '    package "Svc" {',
            '      rectangle "run" as App_Domain_Svc_run',
            '    }',
            '  }',
            '}',
        ]), $output);
        $this->assertStringContainsString("package \"HTTP\" {\n  rectangle \"GET /x\" as HTTP_HTTPGETx<<HTTP>>\n}", $output);
        $this->assertStringContainsString('set separator none', $output);
    }

    public function test_labels_keep_the_original_method_case(): void
    {
        $output = PathUmlGenerator::from([['App\C::dosave', 'App\A::dosave']])
            ->withDisplayNames(['App\A::dosave' => 'App\A::doSave'])
            ->render();

        // A::dosave directly, C::dosave (inherited, no own declaration) by method name
        $this->assertSame(2, substr_count($output, 'rectangle "doSave"'));
    }
}
