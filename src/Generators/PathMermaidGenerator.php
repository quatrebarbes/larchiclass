<?php

namespace Quatrebarbes\Larchiclass\Generators;

/**
 * Call paths as a Mermaid flowchart (see CallGraphGenerator for the API).
 * GitLab and GitHub render it natively in a ```mermaid block.
 */
class PathMermaidGenerator extends CallGraphGenerator
{
    private const NODE_STYLES = [
        'target'    => 'fill:#D8F3DC,stroke:#52B788,font-weight:bold',
        'HTTP'      => 'fill:#F9E3BE,stroke:#E99C16',
        'CLI'       => 'fill:#F9E3BE,stroke:#E99C16',
        'inherited' => 'fill:#EEEEEE,stroke:#999999,stroke-dasharray:3 3',
        'created'   => 'fill:#D8F3DC,stroke:#2D9E4F',
        'updated'   => 'fill:#DDEBFF,stroke:#3A86FF',
        'deleted'   => 'fill:#FFE0E3,stroke:#E63946',
    ];

    private int $subgraphs = 0;

    public function render(): string
    {
        $this->subgraphs = 0;
        $lines = [];

        if ($this->title) {
            // Front matter: YAML double-quoted string
            array_push($lines, '---', 'title: "' . addcslashes($this->title, '"\\') . '"', '---');
        }
        $lines[] = 'flowchart LR';

        array_push($lines, ...$this->subgraphs($this->namespaceTree(), '  '));

        // Edges: links are styled by their index (Mermaid has no link ids)
        $linksByStatus = [];
        foreach ($this->edges() as $index => $edge) {
            $lines[] = "  {$this->id($edge['caller'])} {$this->arrow($edge['kind'])} {$this->id($edge['callee'])}";
            $linksByStatus[$edge['status']][] = $index;
        }

        if ($this->isDiff()) {
            array_push($lines,
                '  subgraph legend["Legend"]',
                '    direction LR',
                '    legend_created["created"]:::created',
                '    legend_updated["updated"]:::updated',
                '    legend_deleted["deleted"]:::deleted',
                // Invisible links lay the legend out in a row; declared last, they leave edge indexes alone
                '    legend_created ~~~ legend_updated ~~~ legend_deleted',
                '  end',
            );
        }

        foreach (self::NODE_STYLES as $style => $css) {
            $lines[] = "  classDef {$style} {$css}";
        }

        // Neutral blocks: some Mermaid themes give each subgraph its own color
        $blocks = [];
        for ($i = 0; $i < $this->subgraphs; $i++) {
            $blocks[] = "sg{$i}";
        }
        if ($this->isDiff()) {
            $blocks[] = 'legend';
        }
        foreach ($blocks as $block) {
            $lines[] = "  style {$block} fill:#FAFAFA,stroke:#BBBBBB";
        }

        if ($this->isDiff()) {
            // Every link colored, or the default would read as "unchanged" and "created" alike
            foreach ($linksByStatus as $status => $indexes) {
                $lines[] = '  linkStyle ' . implode(',', $indexes) . ' stroke:' . self::STATUS_COLORS[$status] . ',stroke-width:2px';
            }
        } elseif ($linksByStatus !== []) {
            $lines[] = '  linkStyle default stroke:#52B788,stroke-width:2px';
        }

        return implode("\n", $lines) . "\n";
    }

    /** @return list<string> */
    private function subgraphs(array $tree, string $indent): array
    {
        $lines = [];
        foreach ($tree['namespaces'] as $label => $child) {
            $lines[] = "{$indent}subgraph sg{$this->subgraphs}[\"{$this->escape($label)}\"]";
            $this->subgraphs++;
            array_push($lines, ...$this->subgraphs($child, $indent . '  '));
            $lines[] = "{$indent}end";
        }
        foreach ($tree['classes'] as $class => $nodes) {
            $lines[] = "{$indent}subgraph sg{$this->subgraphs}[\"{$this->escape($class)}\"]";
            $this->subgraphs++;
            foreach ($nodes as $node) {
                $lines[] = "{$indent}  {$this->node($node)}";
            }
            $lines[] = "{$indent}end";
        }
        foreach ($tree['nodes'] as $node) {
            $lines[] = $indent . $this->node($node);
        }
        return $lines;
    }

    private function node(string $node): string
    {
        $style = $this->nodeStyle($node);
        return "{$this->id($node)}[\"{$this->escape($this->label($node))}\"]" . ($style !== '' ? ":::{$style}" : '');
    }

    /** Prefixed: a bare "end" (or "o…", "x…" after a link) would break the parser */
    private function id(string $node): string
    {
        return 'n_' . $this->alias($node);
    }

    private function arrow(string $kind): string
    {
        return match ($kind) {
            self::INHERITED => '-.-o',
            self::DISPATCH  => '-.->',
            default         => '-->',
        };
    }

    private function escape(string $text): string
    {
        return str_replace(['"', '<', '>'], ['#quot;', '#lt;', '#gt;'], $text);
    }
}
