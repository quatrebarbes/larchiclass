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

    // -- Rendering ---------------------------------------------------------

    public function render(): string
    {
        $lines = [
            '@startuml',
            '',
            'set separator _',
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
            '}',
            '',
        ];

        // Collect all unique nodes
        $allNodes = [];
        foreach ($this->paths as $path) {
            foreach ($path as $node) {
                $allNodes[$node] = true;
            }
        }

        // Declare nodes
        foreach (array_keys($allNodes) as $node) {
            $stereotype = $this->stereotype($node);
            $alias      = $this->alias($node);
            $label      = $this->label($node);
            $lines[]    = "rectangle \"{$label}\" as {$alias}{$stereotype}";
        }

        $lines[] = '';

        // Collect unique edges; paths are ordered root -> target
        $edges = [];
        foreach ($this->paths as $path) {
            for ($i = 0; $i < count($path) - 1; $i++) {
                [$caller, $callee] = [$path[$i], $path[$i + 1]];
                $arrow = match (true) {
                    ($this->inheritedLinks[$caller] ?? null) === $callee              => '-[dotted]-|>',
                    in_array($callee, $this->dispatchLinks[$caller] ?? [], true)      => '..>',
                    default                                                           => '-->',
                };
                $edges["{$this->alias($caller)} {$arrow} {$this->alias($callee)}"] = true;
            }
        }
        array_push($lines, ...array_keys($edges));

        $lines[] = '';
        $lines[] = '@enduml';

        return implode("\n", $lines);
    }

    // -- Helpers -----------------------------------------------------------

    private function stereotype(string $node): string
    {
        if ($this->target !== null && strtolower(ltrim($node, '\\')) === $this->target) {
            return '<<target>>';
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

    private function label(string $node): string
    {
        // Extract only the method name after ::
        if (str_contains($node, '::')) {
            return explode('::', $node, 2)[1];
        }

        // Free function: App\Commands\myFunc() -> myFunc()
        if (preg_match('/(?:^|\\\\)([^\\\\]+\(\))$/', $node, $m)) {
            return $m[1];
        }

        return $node;
    }
}
