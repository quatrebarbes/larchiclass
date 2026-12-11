<?php

namespace Quatrebarbes\Larchiclass\Generators;

/**
 * Converts the result of CallAnalyzer::paths() into a PlantUML diagram.
 *
 * Usage:
 *   $analyzer = CallAnalyzer::for('App\Service\Mailer', 'send');
 *
 *   $uml = PathUmlGenerator::from($analyzer->paths())
 *       ->withInheritedLinks($analyzer->inheritedLinks())
 *       ->withDispatchLinks($analyzer->dispatchLinks())
 *       ->withTarget('App\Service\Mailer::send')
 *       ->render();
 *
 * Diff mode (larchi:diff): withNodeStatuses() / withEdgeStatuses() color the
 * created / updated / deleted methods and calls, and add a legend.
 */
class PathUmlGenerator
{
    /** @var list<list<string>> */
    private readonly array $paths;

    private ?string $target        = null;
    /** @var array<string, string> child::method => parent::method */
    private array   $inheritedLinks = [];
    /** @var array<string, list<string>> supertype::method => [implementation::method] */
    private array   $dispatchLinks  = [];
    private ?string $title          = null;
    /** @var array<string, string> node => original case, from CallAnalyzer::displayNames() */
    private array   $displayNames   = [];
    /** @var array<string, string> node => created|updated|deleted */
    private array   $nodeStatuses   = [];
    /** @var array<string, string> "caller -> callee" => created|deleted|identical */
    private array   $edgeStatuses   = [];

    private const STATUS_COLORS = [
        'created'   => '#2D9E4F',
        'updated'   => '#3A86FF',
        'deleted'   => '#E63946',
        'identical' => '#6C757D',
    ];

    /** @param list<list<string>> $paths */
    private function __construct(array $paths)
    {
        $this->paths = $paths;
    }

    /** @param list<list<string>> $paths */
    public static function from(array $paths): self
    {
        return new self($paths);
    }

    /**
     * Inheritance links from CallAnalyzer::inheritedLinks().
     * Allows distinguishing inherited edges from explicit calls.
     *
     * @param array<string, string> $links
     */
    public function withInheritedLinks(array $links): self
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
    public function withDispatchLinks(array $links): self
    {
        $clone                = clone $this;
        $clone->dispatchLinks = $links;
        return $clone;
    }

    /**
     * FQCN::method of the target method — will be highlighted with a distinct color.
     */
    public function withTarget(string $target): self
    {
        $clone         = clone $this;
        $clone->target = strtolower(ltrim($target, '\\'));
        return $clone;
    }

    /** @param array<string, string> $names node => same node with the method's original case */
    public function withDisplayNames(array $names): self
    {
        $clone               = clone $this;
        $clone->displayNames = $names;
        return $clone;
    }

    public function withTitle(string $title): self
    {
        $clone        = clone $this;
        $clone->title = trim(preg_replace('/\s+/', ' ', $title));
        return $clone;
    }

    /** @param array<string, string> $statuses node => created|updated|deleted */
    public function withNodeStatuses(array $statuses): self
    {
        $clone               = clone $this;
        $clone->nodeStatuses = $statuses;
        return $clone;
    }

    /** @param array<string, string> $statuses "caller -> callee" => created|deleted|identical */
    public function withEdgeStatuses(array $statuses): self
    {
        $clone               = clone $this;
        $clone->edgeStatuses = $statuses;
        return $clone;
    }

    // -- Rendering ---------------------------------------------------------

    public function render(): string
    {
        $lines = [
            '@startuml',
            '',
            'set separator none',
            'left to right direction',
            '',
            'skinparam defaultFontName Monospaced',
            'skinparam componentStyle rectangle',
            'skinparam ArrowThickness 2',
            'skinparam ArrowColor #52B788',
            'skinparam rectangle {',
            '    StereotypeFontSize 0.8',
            '    StereotypeFontStyle<<target>> normal',
            '    FontStyle<<target>> bold',
            '    BackgroundColor<<target>> #D8F3DC',
            '    BorderColor<<target>> #52B788',
            '    BackgroundColor<<HTTP>> #F9E3BE',
            '    BorderColor<<HTTP>> #E99C16',
            '    BackgroundColor<<CLI>> #F9E3BE',
            '    BorderColor<<CLI>> #E99C16',
            '    BackgroundColor<<created>> #D8F3DC',
            '    BorderColor<<created>> ' . self::STATUS_COLORS['created'],
            '    BackgroundColor<<updated>> #DDEBFF',
            '    BorderColor<<updated>> ' . self::STATUS_COLORS['updated'],
            '    BackgroundColor<<deleted>> #FFE0E3',
            '    BorderColor<<deleted>> ' . self::STATUS_COLORS['deleted'],
            '}',
            '',
        ];

        if ($this->title) {
            array_splice($lines, 2, 0, ["title {$this->title}"]);
        }

        // Collect all unique nodes
        $allNodes = [];
        foreach ($this->paths as $path) {
            foreach ($path as $node) {
                $allNodes[$node] = true;
            }
        }

        // Declare nodes, grouped: namespace ("App/Http/Controllers") > class > methods
        $groups = [];
        foreach (array_keys($allNodes) as $node) {
            [$namespace, $class] = $this->group($node);
            $stereotype = $this->stereotype($node);
            $groups[$namespace][$class][] = "rectangle \"{$this->label($node)}\" as {$this->alias($node)}{$stereotype}";
        }
        foreach ($groups as $namespace => $classes) {
            $indent = $namespace === '' ? '' : '  ';
            if ($namespace !== '') {
                $lines[] = "package \"{$namespace}\" {";
            }
            foreach ($classes as $class => $rectangles) {
                if ($class === '') {
                    array_push($lines, ...array_map(fn ($r) => $indent . $r, $rectangles));
                    continue;
                }
                $lines[] = "{$indent}package \"{$class}\" {";
                array_push($lines, ...array_map(fn ($r) => "{$indent}  {$r}", $rectangles));
                $lines[] = "{$indent}}";
            }
            if ($namespace !== '') {
                $lines[] = '}';
            }
        }

        $lines[] = '';

        // Collect unique edges; paths are ordered root -> target
        $edges = [];
        foreach ($this->paths as $path) {
            for ($i = 0; $i < count($path) - 1; $i++) {
                [$caller, $callee] = [$path[$i], $path[$i + 1]];
                $arrow = $this->arrow($caller, $callee);
                $edges["{$this->alias($caller)} {$arrow} {$this->alias($callee)}"] = true;
            }
        }
        array_push($lines, ...array_keys($edges));

        if ($this->isDiff()) {
            $c = self::STATUS_COLORS;
            array_push($lines, '', 'legend right',
                "  <color:{$c['created']}><b>created</b></color>   <color:{$c['updated']}><b>updated</b></color>   <color:{$c['deleted']}><b>deleted</b></color>   <color:{$c['identical']}><b>unchanged</b></color>",
                'endlegend');
        }

        $lines[] = '';
        $lines[] = '@enduml';

        return implode("\n", $lines);
    }

    // -- Helpers -----------------------------------------------------------

    private function isDiff(): bool
    {
        return $this->nodeStatuses !== [] || $this->edgeStatuses !== [];
    }

    private function arrow(string $caller, string $callee): string
    {
        $inherited = ($this->inheritedLinks[$caller] ?? null) === $callee;
        $dispatch  = in_array($callee, $this->dispatchLinks[$caller] ?? [], true);

        if (!$this->isDiff()) {
            return match (true) {
                $inherited => '-[dotted]-|>',
                $dispatch  => '..>',
                default    => '-->',
            };
        }

        // Diff mode: every edge colored, or the default green would read as "created"
        $color = self::STATUS_COLORS[$this->edgeStatuses["{$caller} -> {$callee}"] ?? 'identical'];
        return match (true) {
            $inherited => "-[{$color},dotted]-|>",
            $dispatch  => ".[{$color}].>",
            default    => "-[{$color}]->",
        };
    }

    private function stereotype(string $node): string
    {
        if ($this->target !== null && strtolower(ltrim($node, '\\')) === $this->target) {
            return '<<target>>';
        }
        if (isset($this->nodeStatuses[$node])) {
            return "<<{$this->nodeStatuses[$node]}>>";
        }
        if (str_starts_with($node, '[cycle]')) {
            return '<<inherited>>';
        }
        if (str_starts_with($node, 'HTTP::')) {
            return '<<HTTP>>';
        }
        if (str_starts_with($node, 'CLI::')) {
            return '<<CLI>>';
        }
        return '';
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

    private function alias(string $node): string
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

    /**
     * Group of a node: [namespace with "/" separators, short class name] ('' = none).
     *
     * @return array{string, string}
     */
    private function group(string $node): array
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

    private function label(string $node): string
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
}
