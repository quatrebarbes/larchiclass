<?php

namespace Quatrebarbes\Larchiclass\Analyzers;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use Quatrebarbes\Larchiclass\Sources\DiskSourceReader;
use Quatrebarbes\Larchiclass\Sources\SourceReader;

/**
 * Finds all call paths leading to a target method,
 * tracing back up to HTTP routes or Artisan commands.
 *
 * Works in three passes:
 *
 *  Pass 1 — repo scan → three indexes:
 *    - parentIndex  : FQCN => parent FQCN
 *    - methodIndex  : FQCN => [defined methods]
 *    - callIndex    : callee => [callers]   (explicit calls)
 *
 *  Between passes — injection of synthetic links:
 *    - inheritance: C::M is a caller of P::M (or T::M) when C gets M from its
 *      direct parent P (or a trait T) without overriding it.
 *    - dispatch (polymorphism): S::M is a caller of C::M when C implements M
 *      and S is a supertype of C (ancestor or interface) exposing M, since a
 *      call typed S may land in C at runtime.
 *
 *  Pass 1b — route and Artisan command scan -> entryIndex:
 *    - routes/*.php    : Route::verb('/uri', [Ctrl::class, 'method'])
 *                        Route::verb('/uri', 'Ctrl@method')
 *                        Route::resource/apiResource('/uri', Ctrl::class)
 *    - commands        : classes extending Command, with $signature property
 *    Entry points are injected into callIndex as synthetic nodes
 *    "HTTP::GET /foo" or "CLI::cmd:name".
 *
 *  Pass 2 — DFS from target, walking back through callIndex -> full paths.
 *
 * Usage:
 *   $paths = CallAnalyzer::for('App\Http\Controllers\Controller', 'myMethod')->paths();
 *
 *   CallAnalyzer::for('App\Http\Controllers\Controller', 'myMethod')
 *       ->withinNamespace('App\Http')
 *       ->paths();
 *
 *   CallAnalyzer::for('App\Services\UserService', 'createUser')->entryPoints();
 *   // => ["HTTP POST /api/users", "CLI users:import"]
 *
 *   // Sources of a git ref instead of the working copy; one index, several targets
 *   $analyzer = CallAnalyzer::for('', '')->using(new GitSourceReader('origin/main'));
 *   $analyzer->retarget('App\Services\UserService', 'createUser')->paths();
 */
class CallAnalyzer extends NodeVisitorAbstract
{
    // -- Config ------------------------------------------------------------

    // Not readonly: retarget() reassigns them on a clone (PHP < 8.3 forbids it)
    private string $targetClass;
    private string $targetMethod;
    private ?string $namespaceFilter = null;
    private bool $polymorphism = true;
    private ?SourceReader $reader = null;

    // -- Visitor state (reset per file) ------------------------------------

    private string  $currentFile   = '';
    private string  $currentNs     = '';
    /** @var array<string, string> alias => FQCN */
    private array   $uses          = [];
    private string  $currentClass  = '';
    private ?string $parentClass   = null;
    private string  $currentCaller = '';
    /** @var array<string, string> varName => FQCN */
    private array   $varTypes      = [];
    /** Saved [class, parent, caller, varTypes] of enclosing class-likes (anonymous classes nest). */
    private array   $classStack    = [];

    // -- Global indexes ----------------------------------------------------

    /**
     * Direct inheritance: FQCN => parent FQCN.
     * @var array<string, string>
     */
    private array $parentIndex = [];

    /**
     * Implemented interfaces (classes, enums) / extended interfaces (interfaces).
     * @var array<string, list<string>>
     */
    private array $interfaceIndex = [];

    /**
     * Used traits: FQCN => [trait FQCN, ...]
     * @var array<string, list<string>>
     */
    private array $traitIndex = [];

    /**
     * Methods defined (= declared in the body) per class.
     * FQCN => [methodName (lowercase), ...]
     * @var array<string, list<string>>
     */
    private array $methodIndex = [];

    /**
     * Inverted call index: callee => [caller, ...]
     * Contains explicit calls, inheritance links, and synthetic entry points.
     * @var array<string, list<string>>
     */
    private array $callIndex = [];

    /**
     * Metadata for callers(): callee => caller => [{file, line}]
     * @var array<string, array<string, list<array{caller: string, file: string, line: int}>>>
     */
    private array $callIndexMeta = [];

    /**
     * Synthetic inheritance links: child::method => parent::method (or trait::method)
     * @var array<string, string>
     */
    private array $inheritedLinks = [];

    /**
     * Synthetic dispatch links: supertype::method => [implementation::method, ...]
     * @var array<string, list<string>>
     */
    private array $dispatchLinks = [];

    /** @var array<string, list<string>> */
    private array $supertypeCache = [];

    /**
     * Original case of method nodes, for display: "App\Foo::dosave" => "App\Foo::doSave"
     * @var array<string, string>
     */
    private array $displayNames = [];

    /**
     * HTTP/CLI entry points:
     *   FQCN::method => list<string>   (human-readable labels, e.g. "HTTP GET /api/users")
     * @var array<string, list<string>>
     */
    private array $entryIndex = [];

    private bool $indexed = false;

    // -- Supported HTTP verbs ----------------------------------------------

    private const ROUTE_VERBS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'any', 'match'];

    /**
     * Implicit methods generated by Route::resource() / Route::apiResource().
     * @var array<string, string>  methodName => verb label
     */
    private const RESOURCE_METHODS = [
        'index'   => 'GET',
        'create'  => 'GET',
        'store'   => 'POST',
        'show'    => 'GET',
        'edit'    => 'GET',
        'update'  => 'PUT/PATCH',
        'destroy' => 'DELETE',
    ];

    private const API_RESOURCE_METHODS = [
        'index'   => 'GET',
        'store'   => 'POST',
        'show'    => 'GET',
        'update'  => 'PUT/PATCH',
        'destroy' => 'DELETE',
    ];

    // -- Construction ------------------------------------------------------

    private function __construct(string $targetClass, string $targetMethod)
    {
        $this->targetClass  = ltrim($targetClass, '\\');
        $this->targetMethod = strtolower($targetMethod);
    }

    public static function for(string $targetClass, string $targetMethod): self
    {
        return new self($targetClass, $targetMethod);
    }

    public function withinNamespace(string $prefix): self
    {
        $clone = clone $this;
        $clone->namespaceFilter = ltrim($prefix, '\\');
        return $clone;
    }

    /** Where the sources are read from (default: the working copy, base_path()). */
    public function using(SourceReader $reader): self
    {
        $clone = clone $this;
        $clone->reader = $reader;
        return $clone;
    }

    /**
     * Same index, another target: builds the index once (if needed), so
     * several targets can be analyzed without re-scanning the sources.
     */
    public function retarget(string $targetClass, string $targetMethod): self
    {
        $this->buildIndex();

        $clone = clone $this;
        $clone->targetClass  = ltrim($targetClass, '\\');
        $clone->targetMethod = strtolower($targetMethod);
        return $clone;
    }

    /** Ignore calls typed on a supertype (interface / parent) that may land in the target at runtime. */
    public function withoutPolymorphism(): self
    {
        $clone = clone $this;
        $clone->polymorphism = false;
        return $clone;
    }

    // -- Public entry points -----------------------------------------------

    /**
     * Returns all complete call stacks leading to the target method.
     * Root nodes may be "HTTP::GET /foo" or "CLI::cmd:name".
     * Each path is ordered from root to target.
     *
     * @return list<list<string>>
     */
    public function paths(): array
    {
        $this->buildIndex();

        $target = $this->targetClass . '::' . $this->targetMethod;
        $paths  = [];

        $this->dfs($target, [$target], [$target => true], null, $paths);

        return $paths;
    }

    /**
     * Returns only the direct callers of the target method.
     *
     * @return list<array{caller: string, file: string, line: int}>
     */
    public function callers(): array
    {
        $this->buildIndex();

        $target  = $this->targetClass . '::' . $this->targetMethod;
        $results = [];

        foreach ($this->callIndex[$target] ?? [] as $caller) {
            foreach ($this->callIndexMeta[$target][$caller] ?? [] as $meta) {
                $results[] = $meta;
            }
        }

        return $results;
    }

    /**
     * Whether $caller calls $callee anywhere in the sources: explicit call,
     * inheritance, dispatch or entry point (route / command).
     */
    public function hasCall(string $caller, string $callee): bool
    {
        $this->buildIndex();
        return in_array($caller, $this->callIndex[$callee] ?? [], true);
    }

    /**
     * Methods of the project directly called by $caller (explicit calls only,
     * no inheritance / dispatch link). Calls to methods the project does not
     * define (vendor, magic) are left out.
     *
     * @return list<string>
     */
    public function callees(string $caller): array
    {
        $this->buildIndex();

        $callees = [];
        foreach ($this->callIndexMeta as $callee => $callers) {
            $explicit = array_filter($callers[$caller] ?? [], fn (array $meta) => !str_starts_with($meta['file'], '['));
            if ($explicit === [] || !str_contains($callee, '::')) {
                continue;
            }
            [$class, $method] = explode('::', $callee, 2);
            if (in_array($method, $this->methodsOf($class), true)) {
                $callees[] = $callee;
            }
        }

        return $callees;
    }

    /** @return array<string, string> node => same node with the method's original case */
    public function displayNames(): array
    {
        $this->buildIndex();
        return $this->displayNames;
    }

    /**
     * Returns the synthetic inheritance links injected into the index.
     * Key   = child::method  (the child class that inherits without overriding)
     * Value = parent::method (the class that actually defines the method)
     *
     * @return array<string, string>
     */
    public function inheritedLinks(): array
    {
        $this->buildIndex();
        return $this->inheritedLinks;
    }

    /**
     * Returns the synthetic dispatch links injected into the index.
     * Key   = supertype::method (interface or ancestor the call is typed on)
     * Value = implementation::methods it may dispatch to
     *
     * @return array<string, list<string>>
     */
    public function dispatchLinks(): array
    {
        $this->buildIndex();
        return $this->dispatchLinks;
    }

    /**
     * Returns the HTTP/CLI entry points that lead to the target method.
     * Walks all call stacks and collects labels of root nodes
     * of type "HTTP::..." or "CLI::...".
     *
     * @return list<string>  e.g. ["HTTP POST /api/users", "CLI users:import"]
     */
    public function entryPoints(): array
    {
        $paths   = $this->paths();
        $results = [];

        foreach ($paths as $path) {
            // Synthetic route/command nodes: "HTTP::GET /foo" → "HTTP GET /foo"
            if (preg_match('/^(HTTP|CLI)::(.+)$/', $path[0], $m)) {
                $results[] = "{$m[1]} {$m[2]}";
            }
        }

        return array_values(array_unique($results));
    }

    // -- Index building ----------------------------------------------------

    private function buildIndex(): void
    {
        if ($this->indexed) {
            return;
        }
        $this->indexed = true;

        // Pass 1: scan all PHP files
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $reader = $this->reader();

        foreach ($reader->sourceFiles($this->namespaceFilter) as $file) {
            $this->currentFile = $file;
            $this->resetFileState();

            $ast       = $parser->parse($reader->read($file));
            $traverser = new NodeTraverser();
            $traverser->addVisitor($this);
            $traverser->traverse($ast);
        }

        // Between passes: inject synthetic inheritance links
        $this->injectInheritanceLinks();

        // Pass 1b: scan routes and Artisan commands
        $this->buildEntryIndex();
    }

    /**
     * Inheritance: C::M → P::M (or T::M) when C does not define M itself.
     * Links go to the direct provider only, so A → B → C chains stay complete
     * (C::M → B::M → A::M) and an intermediate B::M can be targeted too.
     *
     * Dispatch: S::M → C::M for every supertype S of C exposing M, when C
     * defines M (body or trait).
     */
    private function injectInheritanceLinks(): void
    {
        $classes = array_keys($this->methodIndex + $this->parentIndex + $this->traitIndex + $this->interfaceIndex);

        foreach ($classes as $class) {
            $own = $this->methodIndex[$class] ?? [];

            foreach ($this->traitIndex[$class] ?? [] as $trait) {
                foreach ($this->methodsOf($trait) as $method) {
                    if (!in_array($method, $own, true)) {
                        $this->addInheritedLink("{$class}::{$method}", "{$trait}::{$method}");
                        $own[] = $method; // trait wins over parent
                    }
                }
            }

            $parent = $this->parentIndex[$class] ?? null;
            if ($parent !== null) {
                foreach ($this->methodsOf($parent) as $method) {
                    if (!in_array($method, $own, true)) {
                        $this->addInheritedLink("{$class}::{$method}", "{$parent}::{$method}");
                    }
                }
            }

            if (!$this->polymorphism) {
                continue;
            }
            foreach ($this->supertypesOf($class) as $super) {
                foreach (array_intersect($own, $this->methodsOf($super)) as $method) {
                    $this->addLink("{$class}::{$method}", "{$super}::{$method}", '[dispatch]');
                    $this->dispatchLinks["{$super}::{$method}"][] = "{$class}::{$method}";
                }
            }
        }
    }

    private function addInheritedLink(string $caller, string $callee): void
    {
        $this->addLink($callee, $caller, '[inherited]');
        $this->inheritedLinks[$caller] = $callee;
    }

    private function addLink(string $callee, string $caller, string $file): void
    {
        if (!in_array($caller, $this->callIndex[$callee] ?? [], true)) {
            $this->callIndex[$callee][] = $caller;
            $this->callIndexMeta[$callee][$caller][] = ['caller' => $caller, 'file' => $file, 'line' => 0];
        }
    }

    /**
     * Every method a class-like exposes: own, from traits, parents and interfaces.
     *
     * @return list<string>
     */
    private function methodsOf(string $fqcn, array $seen = []): array
    {
        if (isset($seen[$fqcn])) {
            return [];
        }
        $seen[$fqcn] = true;

        $methods = $this->methodIndex[$fqcn] ?? [];
        $related = [
            ...$this->traitIndex[$fqcn] ?? [],
            ...$this->interfaceIndex[$fqcn] ?? [],
            ...(isset($this->parentIndex[$fqcn]) ? [$this->parentIndex[$fqcn]] : []),
        ];
        foreach ($related as $other) {
            $methods = [...$methods, ...$this->methodsOf($other, $seen)];
        }

        return array_values(array_unique($methods));
    }

    /**
     * All ancestors and interfaces of a class-like, transitively.
     *
     * @return list<string>
     */
    private function supertypesOf(string $fqcn): array
    {
        if (isset($this->supertypeCache[$fqcn])) {
            return $this->supertypeCache[$fqcn];
        }

        $found = [];
        $queue = [$fqcn];

        while ($queue) {
            $current = array_shift($queue);
            $next    = [...$this->interfaceIndex[$current] ?? []];
            if (isset($this->parentIndex[$current])) {
                $next[] = $this->parentIndex[$current];
            }
            foreach ($next as $super) {
                if (!isset($found[$super]) && $super !== $fqcn) {
                    $found[$super] = true;
                    $queue[]       = $super;
                }
            }
        }

        return $this->supertypeCache[$fqcn] = array_keys($found);
    }

    // -- Pass 1b: routes and commands --------------------------------------

    /**
     * Pass 1b — builds entryIndex then injects synthetic nodes into callIndex.
     */
    private function buildEntryIndex(): void
    {
        $this->scanRouteFiles();
        $this->scanArtisanCommands();
        $this->injectEntryPointsIntoCallIndex();
    }

    /**
     * Scans routes/*.php and detects:
     *   Route::verb('/uri', [Ctrl::class, 'method'])
     *   Route::verb('/uri', 'Ctrl@method')
     *   Route::resource('/uri', Ctrl::class)
     *   Route::apiResource('/uri', Ctrl::class)
     */
    private function scanRouteFiles(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        foreach ($this->reader()->phpFiles('routes') as $routeFile) {
            if (dirname($routeFile) !== 'routes') {
                continue; // top-level route files only
            }
            $ast = $parser->parse($this->reader()->read($routeFile));

            $localUses    = [];
            $entryIndex   = &$this->entryIndex;
            $resourceMethods    = self::RESOURCE_METHODS;
            $apiResourceMethods = self::API_RESOURCE_METHODS;
            $routeVerbs   = self::ROUTE_VERBS;

            $traverser = new NodeTraverser();
            $traverser->addVisitor(
                new class(
                    $routeVerbs,
                    $resourceMethods,
                    $apiResourceMethods,
                    $localUses,
                    $entryIndex
                ) extends NodeVisitorAbstract {

                    public function __construct(
                        private readonly array $routeVerbs,
                        private readonly array $resourceMethods,
                        private readonly array $apiResourceMethods,
                        private array          &$uses,
                        private array          &$entryIndex,
                    ) {}

                    public function enterNode(Node $node): void
                    {
                        if ($node instanceof Node\Stmt\UseUse) {
                            $alias = $node->alias?->toString() ?? $node->name->getLast();
                            $this->uses[$alias] = $node->name->toString();
                        }

                        if (!$node instanceof StaticCall) {
                            return;
                        }
                        if (!$node->class instanceof Node\Name) {
                            return;
                        }
                        if (strtolower($node->class->getLast()) !== 'route') {
                            return;
                        }
                        if (!$node->name instanceof Node\Identifier) {
                            return;
                        }

                        $verb = strtolower($node->name->toString());
                        $args = $node->args;

                        if (count($args) < 2) {
                            return;
                        }

                        $uri = $args[0]->value instanceof Node\Scalar\String_
                            ? $args[0]->value->value
                            : '?';

                        // Route::resource() and Route::apiResource()
                        if ($verb === 'resource' || $verb === 'apiresource') {
                            $fqcn = $this->resolveClassConst($args[1]->value)
                                 ?? ($args[1]->value instanceof Node\Scalar\String_
                                     ? ltrim($args[1]->value->value, '\\')
                                     : null);
                            if ($fqcn === null) {
                                return;
                            }
                            $methods = $verb === 'apiresource'
                                ? $this->apiResourceMethods
                                : $this->resourceMethods;

                            foreach ($methods as $method => $httpVerb) {
                                $key = $fqcn . '::' . $method;
                                $this->entryIndex[$key][] = 'HTTP::' . $httpVerb . ' ' . $uri;
                            }
                            return;
                        }

                        // Standard verbs
                        if (!in_array($verb, $this->routeVerbs, true)) {
                            return;
                        }

                        $action = $args[1]->value;

                        // Array form: [Ctrl::class, 'method']
                        if ($action instanceof Node\Expr\Array_ && count($action->items) >= 2) {
                            $fqcn   = $this->resolveClassConst($action->items[0]->value);
                            $method = $action->items[1]->value instanceof Node\Scalar\String_
                                ? strtolower($action->items[1]->value->value)
                                : null;

                            if ($fqcn !== null && $method !== null) {
                                $key = $fqcn . '::' . $method;
                                $this->entryIndex[$key][] = 'HTTP::' . strtoupper($verb) . ' ' . $uri;
                            }
                            return;
                        }

                        // String form: 'Ctrl@method'
                        if ($action instanceof Node\Scalar\String_ && str_contains($action->value, '@')) {
                            [$class, $method] = explode('@', $action->value, 2);
                            $fqcn = $this->uses[$class] ?? $class;
                            $key  = ltrim($fqcn, '\\') . '::' . strtolower($method);
                            $this->entryIndex[$key][] = 'HTTP::' . strtoupper($verb) . ' ' . $uri;
                        }
                    }

                    private function resolveClassConst(Node\Expr $node): ?string
                    {
                        if (
                            $node instanceof Node\Expr\ClassConstFetch
                            && $node->class instanceof Node\Name
                            && $node->name instanceof Node\Identifier
                            && strtolower($node->name->toString()) === 'class'
                        ) {
                            $alias = $node->class->getLast();
                            $full  = $this->uses[$alias] ?? $node->class->toString();
                            return ltrim($full, '\\');
                        }
                        if ($node instanceof Node\Scalar\String_) {
                            return ltrim($node->value, '\\');
                        }
                        return null;
                    }
                }
            );

            $traverser->traverse($ast);
        }
    }

    /**
     * Walks the parentIndex to find all classes extending
     * (directly or indirectly) Illuminate\Console\Command,
     * then resolves their $signature.
     */
    private function scanArtisanCommands(): void
    {
        foreach (array_keys($this->parentIndex) as $fqcn) {
            if (!$this->isCommandClass($fqcn)) {
                continue;
            }

            $signature = $this->resolveCommandSignature($fqcn);
            if ($signature === null) {
                continue;
            }

            // Command name = first token of the signature (before spaces/options)
            $cmdName = explode(' ', trim($signature))[0];
            $key     = $fqcn . '::handle';

            $this->entryIndex[$key][] = 'CLI::' . $cmdName;
        }
    }

    /**
     * Walks the inheritance chain from $fqcn to detect
     * an ancestor whose short name is "Command".
     * Covers Illuminate\Console\Command and any intermediate subclass.
     */
    private function isCommandClass(string $fqcn): bool
    {
        $current = $fqcn;
        $seen    = [];

        while ($current && !isset($seen[$current])) {
            $seen[$current] = true;
            $short = class_basename($current);
            if (strtolower($short) === 'command') {
                return true;
            }
            $current = $this->parentIndex[$current] ?? null;
        }

        return false;
    }

    /**
     * Attempts to resolve the $signature property of an Artisan command.
     *
     * Strategy 1: PHP reflection (if the class is autoloadable).
     * Strategy 2: Re-scan the AST of the source file to extract the
     *             literal value of the $signature property.
     */
    private function resolveCommandSignature(string $fqcn): ?string
    {
        // Strategy 1 — reflection (only when the autoloader sees these sources)
        if ($this->reader()->canAutoload() && class_exists($fqcn)) {
            try {
                $ref  = new \ReflectionClass($fqcn);
                $prop = $ref->getProperty('signature');
                $prop->setAccessible(true);

                // Instantiate without dependencies (static property or class default)
                if ($prop->isStatic()) {
                    return $prop->getValue();
                }

                // Default value declared in the class
                $defaults = $ref->getDefaultProperties();
                if (isset($defaults['signature'])) {
                    return (string) $defaults['signature'];
                }
            } catch (\Throwable) {
                // Fall through to strategy 2
            }
        }

        // Strategy 2 — AST
        return $this->extractSignatureFromAst($fqcn);
    }

    /**
     * Re-parses the class source file to extract the literal value
     * of the $signature property without instantiating the class.
     */
    private function extractSignatureFromAst(string $fqcn): ?string
    {
        $file = $this->reader()->fileForClass($fqcn);
        if ($file === null) {
            return null;
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast    = $parser->parse($this->reader()->read($file));

        $signature = null;
        $shortName = class_basename($fqcn);

        $traverser = new NodeTraverser();
        $traverser->addVisitor(
            new class($shortName, $signature) extends NodeVisitorAbstract {
                private bool $inClass = false;

                public function __construct(
                    private readonly string $shortName,
                    public ?string          &$signature,
                ) {}

                public function enterNode(Node $node): void
                {
                    if ($node instanceof Node\Stmt\Class_) {
                        if ($node->name?->toString() === $this->shortName) {
                            $this->inClass = true;
                        }
                    }

                    if ($this->inClass && $node instanceof Node\Stmt\Property) {
                        foreach ($node->props as $prop) {
                            if (
                                $prop->name->toString() === 'signature'
                                && $prop->default instanceof Node\Scalar\String_
                            ) {
                                $this->signature = $prop->default->value;
                            }
                        }
                    }
                }

                public function leaveNode(Node $node): void
                {
                    if ($node instanceof Node\Stmt\Class_) {
                        $this->inClass = false;
                    }
                }
            }
        );

        $traverser->traverse($ast);

        return $signature;
    }

    /**
     * Injects entry points into callIndex as synthetic nodes.
     * "HTTP::GET /api/users" becomes a "caller" of "App\Http\Controllers\UserCtrl::index".
     */
    private function injectEntryPointsIntoCallIndex(): void
    {
        foreach ($this->entryIndex as $callee => $labels) {
            foreach ($labels as $label) {
                if (!in_array($label, $this->callIndex[$callee] ?? [], true)) {
                    $this->callIndex[$callee][] = $label;
                    $this->callIndexMeta[$callee][$label][] = [
                        'caller' => $label,
                        'file'   => '[route/command]',
                        'line'   => 0,
                    ];
                }
            }
        }
    }

    // -- Recursive DFS -----------------------------------------------------

    /**
     * @param string              $node      Current node (callee)
     * @param list<string>        $pathSoFar Path built so far (root -> target)
     * @param array<string, true> $visited   Nodes in the current path (cycle guard)
     * @param string|null         $receiver  Runtime class of $this, known once a dispatch link
     *                                       was followed: inheritance links must stay in its hierarchy
     * @param list<list<string>>  $paths     Accumulated results
     */
    private function dfs(string $node, array $pathSoFar, array $visited, ?string $receiver, array &$paths): bool
    {
        $nodeClass   = explode('::', $node)[0];
        $viaDispatch = isset($pathSoFar[1]) && in_array($pathSoFar[1], $this->dispatchLinks[$node] ?? [], true);

        $next = [];
        foreach ($this->callIndex[$node] ?? [] as $caller) {
            $callerClass = explode('::', $caller)[0];

            if (in_array($node, $this->dispatchLinks[$caller] ?? [], true)) {
                // Chained dispatch is redundant: every supertype already links straight to the receiver
                if ($receiver !== null) {
                    continue;
                }
                $next[$caller] = $nodeClass;
            } elseif (($this->inheritedLinks[$caller] ?? null) === $node) {
                // e.g. reached A::foo by dispatch from D::foo: sibling B::foo never runs D's code
                if (!$this->inReceiverHierarchy($callerClass, $receiver)) {
                    continue;
                }
                $next[$caller] = $receiver;
            } elseif ($callerClass !== $nodeClass && $this->isSubtype($callerClass, $nodeClass)) {
                // Subclass calling S::m explicitly = parent::m(): static binding, same $this
                if ($viaDispatch || !$this->inReceiverHierarchy($callerClass, $receiver)) {
                    continue;
                }
                $next[$caller] = $receiver;
            } else {
                // Explicit call: $this is still the receiver only inside its own hierarchy
                $next[$caller] = $receiver !== null && $this->isSubtype($receiver, $callerClass) ? $receiver : null;
            }
        }

        $produced = false;
        foreach ($next as $caller => $callerReceiver) {
            if (isset($visited[$caller])) {
                // Under dispatch, loops come from parent::method() calls, not real recursion
                if ($callerReceiver === null) {
                    $paths[]  = array_merge(['[cycle] ' . $caller], $pathSoFar);
                    $produced = true;
                }
                continue;
            }

            $produced = $this->dfs(
                $caller,
                array_merge([$caller], $pathSoFar),
                $visited + [$caller => true],
                $callerReceiver,
                $paths,
            ) || $produced;
        }

        // No caller led anywhere: this node is a root, unless it is a synthetic node reached
        // while following a dispatch that the receiver cannot be invoked through
        // (an interface method nobody calls, an abstract method of an intermediate class).
        $noise = $viaDispatch || ($receiver !== null
            && $this->isSynthetic($node, $pathSoFar[1])
            && !$this->isSubtype($nodeClass, $receiver));
        if (!$produced && !$noise) {
            $paths[]  = $pathSoFar;
            $produced = true;
        }

        return $produced;
    }

    private function isSynthetic(string $caller, string $callee): bool
    {
        return ($this->inheritedLinks[$caller] ?? null) === $callee
            || in_array($callee, $this->dispatchLinks[$caller] ?? [], true);
    }

    private function inReceiverHierarchy(string $class, ?string $receiver): bool
    {
        return $receiver === null || $this->isSubtype($class, $receiver) || $this->isSubtype($receiver, $class);
    }

    private function isSubtype(string $class, string $super): bool
    {
        return $class === $super || in_array($super, $this->supertypesOf($class), true);
    }

    // -- NodeVisitorAbstract -----------------------------------------------

    public function enterNode(Node $node): void
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->currentNs = $node->name?->toString() ?? '';
            $this->uses      = [];
        }

        if ($node instanceof Node\Stmt\UseUse) {
            $alias              = $node->alias?->toString() ?? $node->name->getLast();
            $this->uses[$alias] = $node->name->toString();
        }

        if ($node instanceof Node\Stmt\ClassLike) {
            $this->classStack[] = [$this->currentClass, $this->parentClass, $this->currentCaller, $this->varTypes];

            // shortcut: anonymous classes share one name per namespace, enough for a call graph
            $this->currentClass = $this->qualify($node->name?->toString() ?? 'class@anonymous');
            $this->parentClass  = $node instanceof Node\Stmt\Class_ && $node->extends
                ? $this->resolveName($node->extends->toString())
                : null;
            $this->varTypes     = [];

            if ($this->parentClass !== null) {
                $this->parentIndex[$this->currentClass] = $this->parentClass;
            }

            $interfaces = match (true) {
                $node instanceof Node\Stmt\Class_, $node instanceof Node\Stmt\Enum_ => $node->implements,
                $node instanceof Node\Stmt\Interface_                               => $node->extends,
                default                                                             => [],
            };
            foreach ($interfaces as $name) {
                $this->interfaceIndex[$this->currentClass][] = $this->resolveName($name->toString());
            }
        }

        if ($node instanceof Node\Stmt\TraitUse) {
            foreach ($node->traits as $name) {
                $this->traitIndex[$this->currentClass][] = $this->resolveName($name->toString());
            }
        }

        if ($node instanceof Node\Stmt\Property && $node->type instanceof Node\Name) {
            $resolved = $this->resolveName($node->type->toString());
            foreach ($node->props as $prop) {
                $this->varTypes[$prop->name->toString()] = $resolved;
            }
        }

        if ($node instanceof ClassMethod) {
            $methodName = strtolower($node->name->toString());
            $this->methodIndex[$this->currentClass][] = $methodName;

            $this->currentCaller = $this->currentClass . '::' . $methodName;
            $this->displayNames[$this->currentCaller] = $this->currentClass . '::' . $node->name->toString();
            $this->collectParamTypes($node->params);
        }

        if ($node instanceof Function_) {
            $prefix              = $this->currentNs ? $this->currentNs . '\\' : '';
            $this->currentCaller = $prefix . $node->name->toString() . '()';
            $this->collectParamTypes($node->params);
        }

        if ($node instanceof MethodCall && $node->name instanceof Node\Identifier) {
            $method = strtolower($node->name->toString());
            $type   = $this->resolveVarType($node->var);
            if ($type !== null && $this->isInFilteredNamespace()) {
                $this->recordCall(ltrim($type, '\\') . '::' . $method, $node->getLine());
            }
        }

        if ($node instanceof StaticCall && $node->name instanceof Node\Identifier) {
            $method = strtolower($node->name->toString());
            $type   = $this->resolveStaticClass($node->class);
            if ($type !== null && $this->isInFilteredNamespace()) {
                $this->recordCall(ltrim($type, '\\') . '::' . $method, $node->getLine());
            }
        }
    }

    public function leaveNode(Node $node): void
    {
        if ($node instanceof Node\Stmt\ClassLike) {
            [$this->currentClass, $this->parentClass, $this->currentCaller, $this->varTypes] = array_pop($this->classStack);
        }
        if ($node instanceof ClassMethod || $node instanceof Function_) {
            $this->currentCaller = '';
        }
    }

    // -- Index recording ---------------------------------------------------

    private function recordCall(string $callee, int $line): void
    {
        $caller = $this->currentCaller ?: '(top-level)';

        if (!in_array($caller, $this->callIndex[$callee] ?? [], true)) {
            $this->callIndex[$callee][] = $caller;
        }

        $this->callIndexMeta[$callee][$caller][] = [
            'caller' => $caller,
            'file'   => $this->currentFile,
            'line'   => $line,
        ];
    }

    // -- Visitor helpers ---------------------------------------------------

    private function reader(): SourceReader
    {
        return $this->reader ??= new DiskSourceReader();
    }

    private function resetFileState(): void
    {
        $this->currentNs     = '';
        $this->uses          = [];
        $this->currentClass  = '';
        $this->parentClass   = null;
        $this->currentCaller = '';
        $this->varTypes      = [];
        $this->classStack    = [];
    }

    private function isInFilteredNamespace(): bool
    {
        if ($this->namespaceFilter === null) {
            return true;
        }
        return str_starts_with($this->currentNs, $this->namespaceFilter);
    }

    private function resolveVarType(Node\Expr $expr): ?string
    {
        if ($expr instanceof Node\Expr\Variable && is_string($expr->name)) {
            return match ($expr->name) {
                'this'  => $this->currentClass ?: null,
                default => $this->varTypes[$expr->name] ?? null,
            };
        }
        if ($expr instanceof Node\Expr\PropertyFetch
            && $expr->var instanceof Node\Expr\Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier
        ) {
            return $this->varTypes[$expr->name->toString()] ?? null;
        }
        return null;
    }

    private function resolveStaticClass(Node $class): ?string
    {
        if (!$class instanceof Node\Name) {
            return null;
        }
        return match (strtolower($class->toString())) {
            'self', 'static' => $this->currentClass ?: null,
            'parent'         => $this->parentClass,
            default          => $this->resolveName($class->toString()),
        };
    }

    /** @param Node\Param[] $params */
    private function collectParamTypes(array $params): void
    {
        foreach ($params as $param) {
            if (!$param->type instanceof Node\Name) {
                continue;
            }
            $resolved = $this->resolveName($param->type->toString());
            if ($param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                $this->varTypes[$param->var->name] = $resolved;
            }
        }
    }

    private function qualify(string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        return $this->currentNs ? $this->currentNs . '\\' . $name : $name;
    }

    private function resolveName(string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $parts = explode('\\', $name);
        if (isset($this->uses[$parts[0]])) {
            $parts[0] = $this->uses[$parts[0]];
            return implode('\\', $parts);
        }
        return $this->qualify($name);
    }
}
