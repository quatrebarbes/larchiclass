<?php

namespace Quatrebarbes\Larchiclass\Generators;

/**
 * Call paths (CallAnalyzer::paths()) as a graph to render: nodes grouped by
 * namespace and class, deduplicated edges with their kind and diff status.
 * Subclasses only write the diagram syntax (PlantUML, Mermaid).
 *
 * Usage:
 *   $analyzer = CallAnalyzer::for('App\Service\Mailer', 'send');
 *
 *   $diagram = PathUmlGenerator::from($analyzer->paths())   // or PathMermaidGenerator
 *       ->withInheritedLinks($analyzer->inheritedLinks())
 *       ->withDispatchLinks($analyzer->dispatchLinks())
 *       ->withDisplayNames($analyzer->displayNames())
 *       ->withTarget('App\Service\Mailer::send')
 *       ->render();
 *
 * Diff mode (larchi:diff): withNodeStatuses() / withEdgeStatuses() color the
 * created / updated / deleted methods and calls, and add a legend.
 */
abstract class CallGraphGenerator
{
    public const CALL      = 'call';
    public const INHERITED = 'inherited';
    public const DISPATCH  = 'dispatch';

    protected const STATUS_COLORS = [
        'created'   => '#2D9E4F',
        'updated'   => '#3A86FF',
        'deleted'   => '#E63946',
        'identical' => '#6C757D',
    ];

    /** @var list<list<string>> */
    protected readonly array $paths;

    protected ?string $target        = null;
    /** @var array<string, string> child::method => parent::method */
    protected array   $inheritedLinks = [];
    /** @var array<string, list<string>> supertype::method => [implementation::method] */
    protected array   $dispatchLinks  = [];
    protected ?string $title          = null;
    /** @var array<string, string> node => original case, from CallAnalyzer::displayNames() */
    protected array   $displayNames   = [];
    /** @var array<string, string> node => created|updated|deleted */
    protected array   $nodeStatuses   = [];
    /** @var array<string, string> "caller -> callee" => created|deleted|identical */
    protected array   $edgeStatuses   = [];

    /** @param list<list<string>> $paths */
    final private function __construct(array $paths)
    {
        $this->paths = $paths;
    }

    /** @param list<list<string>> $paths */
    public static function from(array $paths): static
    {
        return new static($paths);
    }

    abstract public function render(): string;

    /**
     * Inheritance links from CallAnalyzer::inheritedLinks().
     * Allows distinguishing inherited edges from explicit calls.
     *
     * @param array<string, string> $links
     */
    public function withInheritedLinks(array $links): static
    {
        $clone                 = clone $this;
        $clone->inheritedLinks = $links;
        return $clone;
    }

    /**
     * Dispatch links from CallAnalyzer::dispatchLinks(): a call typed on a
     * supertype that may land in an implementation at runtime.
     *
     * @param array<string, list<string>> $links
     */
    public function withDispatchLinks(array $links): static
    {
        $clone                = clone $this;
        $clone->dispatchLinks = $links;
        return $clone;
    }

    /**
     * FQCN::method of the target method — will be highlighted with a distinct color.
     */
    public function withTarget(string $target): static
    {
        $clone         = clone $this;
        $clone->target = strtolower(ltrim($target, '\\'));
        return $clone;
    }

    /** @param array<string, string> $names node => same node with the method's original case */
    public function withDisplayNames(array $names): static
    {
        $clone               = clone $this;
        $clone->displayNames = $names;
        return $clone;
    }

    public function withTitle(string $title): static
    {
        $clone        = clone $this;
        $clone->title = trim(preg_replace('/\s+/', ' ', $title));
        return $clone;
    }

    /** @param array<string, string> $statuses node => created|updated|deleted */
    public function withNodeStatuses(array $statuses): static
    {
        $clone               = clone $this;
        $clone->nodeStatuses = $statuses;
        return $clone;
    }

    /** @param array<string, string> $statuses "caller -> callee" => created|deleted|identical */
    public function withEdgeStatuses(array $statuses): static
    {
        $clone               = clone $this;
        $clone->edgeStatuses = $statuses;
        return $clone;
    }

    // -- Graph -------------------------------------------------------------

    /**
     * Unique nodes as a namespace tree. Shared segments become a common level,
     * chains without branching are merged ("Sing4u/Workflow/Projet"):
     *
     *   App
     *   ├── Http/Controllers  > ProjetController > [methods]
     *   └── Sing4u/Workflow/Projet > ProjectCommandeRepository > [methods]
     *
     * @return array{namespaces: array<string, array>, classes: array<string, list<string>>, nodes: list<string>}
     *   namespaces: label => subtree, classes: short class name => [node], nodes: loose nodes
     */
    protected function namespaceTree(): array
    {
        $root = ['namespaces' => [], 'classes' => [], 'nodes' => []];

        $seen = [];
        foreach ($this->paths as $path) {
            foreach ($path as $node) {
                if (isset($seen[$node])) {
                    continue;
                }
                $seen[$node] = true;

                [$namespace, $class] = $this->group($node);
                $level = &$root;
                foreach ($namespace === '' ? [] : explode('/', $namespace) as $segment) {
                    $level['namespaces'][$segment] ??= ['namespaces' => [], 'classes' => [], 'nodes' => []];
                    $level = &$level['namespaces'][$segment];
                }
                if ($class === '') {
                    $level['nodes'][] = $node;
                } else {
                    $level['classes'][$class][] = $node;
                }
                unset($level);
            }
        }

        return $this->compress($root);
    }

    private function compress(array $tree): array
    {
        $namespaces = [];
        foreach ($tree['namespaces'] as $label => $child) {
            // Only one sub-namespace and nothing else: merge "A" + "B" into "A/B"
            while (count($child['namespaces']) === 1 && $child['classes'] === [] && $child['nodes'] === []) {
                $label .= '/' . array_key_first($child['namespaces']);
                $child  = reset($child['namespaces']);
            }
            $namespaces[$label] = $this->compress($child);
        }
        $tree['namespaces'] = $namespaces;

        return $tree;
    }

    /**
     * Unique edges, in path order (paths are ordered root -> target).
     *
     * @return list<array{caller: string, callee: string, kind: string, status: string}>
     */
    protected function edges(): array
    {
        $edges = [];
        foreach ($this->paths as $path) {
            for ($i = 0; $i < count($path) - 1; $i++) {
                [$caller, $callee] = [$path[$i], $path[$i + 1]];
                $edges["{$caller} -> {$callee}"] ??= [
                    'caller' => $caller,
                    'callee' => $callee,
                    'kind'   => match (true) {
                        ($this->inheritedLinks[$caller] ?? null) === $callee         => self::INHERITED,
                        in_array($callee, $this->dispatchLinks[$caller] ?? [], true) => self::DISPATCH,
                        default                                                      => self::CALL,
                    },
                    'status' => $this->edgeStatuses["{$caller} -> {$callee}"] ?? 'identical',
                ];
            }
        }
        return array_values($edges);
    }

    protected function isDiff(): bool
    {
        return $this->nodeStatuses !== [] || $this->edgeStatuses !== [];
    }

    /** Style of a node: target, created/updated/deleted, inherited (cycle), HTTP, CLI, or '' */
    protected function nodeStyle(string $node): string
    {
        return match (true) {
            $this->target !== null && strtolower(ltrim($node, '\\')) === $this->target => 'target',
            isset($this->nodeStatuses[$node])                                          => $this->nodeStatuses[$node],
            str_starts_with($node, '[cycle]')                                          => 'inherited',
            str_starts_with($node, 'HTTP::')                                           => 'HTTP',
            str_starts_with($node, 'CLI::')                                            => 'CLI',
            default                                                                    => '',
        };
    }

    /**
     * Group of a node: [namespace with "/" separators, short class name] ('' = none).
     *
     * @return array{string, string}
     */
    protected function group(string $node): array
    {
        if (preg_match('/^(HTTP|CLI)::/', $node, $m)) {
            return [$m[1], ''];
        }
        $node = preg_replace('/^\[cycle\] /', '', $node);

        if (str_contains($node, '::')) {
            $parts = explode('\\', explode('::', $node, 2)[0]);
            $class = array_pop($parts);
            return [implode('/', $parts), $class];
        }
        if (str_ends_with($node, '()') && str_contains($node, '\\')) {
            $parts = explode('\\', $node);
            array_pop($parts);
            return [implode('/', $parts), ''];
        }
        return ['', ''];
    }

    protected function label(string $node): string
    {
        // Extract only the method name after ::, in its original case
        if (str_contains($node, '::')) {
            return explode('::', $this->displayName($node), 2)[1];
        }

        // Free function: App\Commands\myFunc() -> myFunc()
        if (preg_match('/(?:^|\\\\)([^\\\\]+\(\))$/', $node, $m)) {
            return $m[1];
        }

        return $node;
    }

    protected function alias(string $node): string
    {
        $res = $node;
        $res = preg_replace('/[^a-zA-Z0-9_]/', '_', $res);
        $res = preg_replace('/_+/', '_', $res);
        $res = preg_replace('/_$/', '', $res);
        $res = preg_replace('/^_/', '', $res);

        if (str_starts_with($node, 'HTTP::')) {
            $res = 'HTTP_' . preg_replace('/_+/', '', $res);
        }
        if (str_starts_with($node, 'CLI::')) {
            $res = 'CLI_' . preg_replace('/_+/', '', $res);
        }

        return $res;
    }

    private function displayName(string $node): string
    {
        if (isset($this->displayNames[$node])) {
            return $this->displayNames[$node];
        }
        // Inherited without override (C::foo defined in A): borrow the case of any method of that name
        [$class, $method] = explode('::', $node, 2);
        foreach ($this->displayNames as $key => $name) {
            if (str_ends_with($key, '::' . $method)) {
                return $class . '::' . explode('::', $name, 2)[1];
            }
        }
        return $node;
    }
}
