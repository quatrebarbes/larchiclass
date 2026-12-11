<?php

namespace Quatrebarbes\Larchiclass\Tests;

use Orchestra\Testbench\TestCase;
use Quatrebarbes\Larchiclass\Analyzers\CallAnalyzer;

/** End-to-end: parses tests/Fixtures/CallGraph (never autoloaded, only read). */
class CallAnalyzerInheritanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->setBasePath(__DIR__ . '/Fixtures/CallGraph');
    }

    /** @return list<string> paths rendered as "a -> b -> c" */
    private function paths(string $target, bool $polymorphism = true): array
    {
        [$class, $method] = explode('::', $target);
        $analyzer = CallAnalyzer::for($class, $method);
        if (! $polymorphism) {
            $analyzer = $analyzer->withoutPolymorphism();
        }
        $paths = array_map(fn ($p) => implode(' -> ', $p), $analyzer->paths());
        sort($paths);

        return $paths;
    }

    public function test_multi_level_extends_chain(): void
    {
        $this->assertSame([
            'App\Callers::viaa -> App\A::foo',
            'App\Callers::viab -> App\B::foo -> App\A::foo',
            'App\Callers::viac -> App\C::foo -> App\B::foo -> App\A::foo',
            'App\Callers::viad -> App\D::foo -> App\A::foo', // parent::foo()
        ], $this->paths('App\A::foo'));
    }

    public function test_intermediate_class_can_be_targeted(): void
    {
        $this->assertSame([
            'App\Callers::viab -> App\B::foo',
            'App\Callers::viac -> App\C::foo -> App\B::foo',
        ], $this->paths('App\B::foo'));
    }

    public function test_override_reached_through_parent_type_but_not_siblings(): void
    {
        $this->assertSame([
            'App\Callers::viaa -> App\A::foo -> App\D::foo',
            'App\Callers::viad -> App\D::foo',
        ], $this->paths('App\D::foo'));
    }

    public function test_interface_dispatch_up_to_route(): void
    {
        $this->assertSame([
            'HTTP::GET /repo -> App\Callers::viarepo -> App\Repo::save -> App\EloquentRepo::save',
        ], $this->paths('App\EloquentRepo::save'));

        $this->assertSame(['HTTP GET /repo'], CallAnalyzer::for('App\EloquentRepo', 'save')->entryPoints());
    }

    public function test_interface_inheriting_interface(): void
    {
        $this->assertSame([
            'App\Callers2::viauserrepo -> App\UserRepo::find -> App\DbUserRepo::find',
        ], $this->paths('App\DbUserRepo::find'));
    }

    public function test_abstract_template_method(): void
    {
        $this->assertSame([
            'App\Callers2::vialeaf -> App\LeafImpl::run -> App\MidImpl::run -> App\AbsBase::run -> App\AbsBase::handle -> App\LeafImpl::handle',
            'App\Callers2::viamid -> App\MidImpl::run -> App\AbsBase::run -> App\AbsBase::handle -> App\LeafImpl::handle',
        ], $this->paths('App\LeafImpl::handle'));
    }

    public function test_template_method_keeps_concrete_root_and_skips_siblings(): void
    {
        // PullOther::__invoke runs Pull::fetch, never PullHost::fetch
        $this->assertSame([
            'App\PullHost::__invoke -> App\Pull::__invoke -> App\Sync::__invoke -> App\Sync::fetch -> App\PullHost::fetch',
        ], $this->paths('App\PullHost::fetch'));
    }

    public function test_trait_methods(): void
    {
        $this->assertSame(['App\Callers::viau -> App\U::bar -> App\T::bar'], $this->paths('App\T::bar'));
    }

    public function test_without_polymorphism_keeps_only_exact_types(): void
    {
        $this->assertSame(['App\EloquentRepo::save'], $this->paths('App\EloquentRepo::save', false));
        $this->assertSame(['App\Callers::viad -> App\D::foo'], $this->paths('App\D::foo', false));
    }
}
