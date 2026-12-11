<?php

namespace Quatrebarbes\Larchiclass\Analyzers;

use Quatrebarbes\Larchiclass\Sources\SourceReader;

/**
 * Call paths impacted by the changes between two versions of a project.
 *
 * Targets = methods created, updated or deleted (MethodChangeAnalyzer).
 * Their call paths (up to routes / commands) and their direct callees are computed on both versions, then each edge gets a status
 * against the WHOLE call graph of the other version, not only its paths:
 * an old call that becomes reachable through a new one stays "identical".
 *
 * Usage:
 *   $diff = CallDiffAnalyzer::between(new GitSourceReader('origin/main'), new DiskSourceReader())->analyze();
 */
class CallDiffAnalyzer
{
    public const CREATED   = 'created';
    public const UPDATED   = 'updated';
    public const DELETED   = 'deleted';
    public const IDENTICAL = 'identical';

    private bool $polymorphism = true;

    private function __construct(
        private readonly SourceReader $base,
        private readonly SourceReader $head,
    ) {}

    public static function between(SourceReader $base, SourceReader $head): self
    {
        return new self($base, $head);
    }

    public function withoutPolymorphism(): self
    {
        $clone = clone $this;
        $clone->polymorphism = false;
        return $clone;
    }

    /**
     * @return array{
     *   paths: list<list<string>>,
     *   inheritedLinks: array<string, string>,
     *   dispatchLinks: array<string, list<string>>,
     *   displayNames: array<string, string>,
     *   nodeStatuses: array<string, string>,
     *   edgeStatuses: array<string, string>,
     * }  edgeStatuses keys are "caller -> callee"
     */
    public function analyze(): array
    {
        $changes = MethodChangeAnalyzer::compare($this->base, $this->head);

        $nodeStatuses = [];
        foreach ([self::CREATED, self::UPDATED, self::DELETED] as $status) {
            foreach ($changes[$status] as $method) {
                $nodeStatuses[$method] = $status;
            }
        }

        $base = $this->analyzer($this->base);
        $head = $this->analyzer($this->head);

        $paths        = [];
        $edgeStatuses = [];
        foreach ([[$base, $head, self::DELETED], [$head, $base, self::CREATED]] as [$side, $other, $missing]) {
            foreach (array_keys($nodeStatuses) as $target) {
                [$class, $method] = explode('::', $target, 2);
                foreach ($side->retarget($class, $method)->paths() as $path) {
                    $paths[] = $path;
                    for ($i = 0; $i < count($path) - 1; $i++) {
                        $caller = preg_replace('/^\[cycle\] /', '', $path[$i]);
                        $edgeStatuses["{$path[$i]} -> {$path[$i + 1]}"] = $other->hasCall($caller, $path[$i + 1])
                            ? self::IDENTICAL
                            : $missing;
                    }
                }
                // Downstream too: what the changed method calls
                foreach ($side->callees($target) as $callee) {
                    $paths[] = [$target, $callee];
                    $edgeStatuses["{$target} -> {$callee}"] = $other->hasCall($target, $callee) ? self::IDENTICAL : $missing;
                }
            }
        }

        return [
            'paths'          => $paths,
            // shortcut: on a conflict (child moved to another parent) head wins, the base edge then renders as a plain call
            'inheritedLinks' => array_merge($base->inheritedLinks(), $head->inheritedLinks()),
            'dispatchLinks'  => array_map(
                fn (array $links) => array_values(array_unique($links)),
                array_merge_recursive($base->dispatchLinks(), $head->dispatchLinks()),
            ),
            'displayNames'   => array_merge($base->displayNames(), $head->displayNames()),
            'nodeStatuses'   => $nodeStatuses,
            'edgeStatuses'   => $edgeStatuses,
        ];
    }

    private function analyzer(SourceReader $reader): CallAnalyzer
    {
        $analyzer = CallAnalyzer::for('', '')->using($reader);
        return $this->polymorphism ? $analyzer : $analyzer->withoutPolymorphism();
    }
}
