<?php

namespace Quatrebarbes\Larchiclass\Generators;

/** Call paths as a PlantUML diagram (see CallGraphGenerator for the API). */
class PathUmlGenerator extends CallGraphGenerator
{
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

        array_push($lines, ...$this->packages($this->namespaceTree(), ''));
        $lines[] = '';

        foreach ($this->edges() as $edge) {
            $lines[] = "{$this->alias($edge['caller'])} {$this->arrow($edge)} {$this->alias($edge['callee'])}";
        }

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

    /** @return list<string> */
    private function packages(array $tree, string $indent): array
    {
        $lines = [];
        foreach ($tree['namespaces'] as $label => $child) {
            $lines[] = "{$indent}package \"{$label}\" {";
            array_push($lines, ...$this->packages($child, $indent . '  '));
            $lines[] = "{$indent}}";
        }
        foreach ($tree['classes'] as $class => $nodes) {
            $lines[] = "{$indent}package \"{$class}\" {";
            foreach ($nodes as $node) {
                $lines[] = "{$indent}  {$this->rectangle($node)}";
            }
            $lines[] = "{$indent}}";
        }
        foreach ($tree['nodes'] as $node) {
            $lines[] = $indent . $this->rectangle($node);
        }
        return $lines;
    }

    private function rectangle(string $node): string
    {
        $style = $this->nodeStyle($node);
        return "rectangle \"{$this->label($node)}\" as {$this->alias($node)}" . ($style !== '' ? "<<{$style}>>" : '');
    }

    /** @param array{kind: string, status: string} $edge */
    private function arrow(array $edge): string
    {
        if (!$this->isDiff()) {
            return match ($edge['kind']) {
                self::INHERITED => '-[dotted]-|>',
                self::DISPATCH  => '..>',
                default         => '-->',
            };
        }

        // Diff mode: every edge colored, or the default green would read as "created"
        $color = self::STATUS_COLORS[$edge['status']];
        return match ($edge['kind']) {
            self::INHERITED => "-[{$color},dotted]-|>",
            self::DISPATCH  => ".[{$color}].>",
            default         => "-[{$color}]->",
        };
    }
}
