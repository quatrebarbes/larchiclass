<?php

namespace Quatrebarbes\Larchiclass\Commands;

use Illuminate\Console\Command;
use Quatrebarbes\Larchiclass\Analyzers\CallDiffAnalyzer;
use Quatrebarbes\Larchiclass\Generators\PathMermaidGenerator;
use Quatrebarbes\Larchiclass\Generators\PathUmlGenerator;
use Quatrebarbes\Larchiclass\Sources\DiskSourceReader;
use Quatrebarbes\Larchiclass\Sources\GitSourceReader;

class LarchiDiffCommand extends Command
{
    protected $signature = 'larchi:diff
        {--base= : Git ref to compare with (e.g. origin/main, a commit SHA)}
        {--head= : Git ref of the new version (default: the working copy, uncommitted changes included)}
        {--format=mermaid : Diagram format: mermaid or plantuml}
        {--output= : Output file path (default: larchi-diff.mmd or larchi-diff.puml)}
        {--svg : Also export an SVG next to it (needs mmdc for mermaid, plantuml for plantuml)}
        {--title= : Diagram title (e.g. the merge request title)}
        {--no-polymorphism : Ignore calls typed on an interface or parent class that may land in a method at runtime}';

    protected $description = 'Diagram the call paths impacted by the methods created, updated or deleted since a git ref.';

    public function handle(): int
    {
        $baseRef = (string) $this->option('base');
        $headRef = (string) $this->option('head');
        $format  = (string) $this->option('format');

        $generatorClass = self::FORMATS[$format] ?? null;
        if ($generatorClass === null) {
            $this->error("Unknown format [{$format}]: use " . implode(' or ', array_keys(self::FORMATS)) . '.');
            return self::FAILURE;
        }
        $output = $this->option('output') ?: 'larchi-diff.' . self::EXTENSIONS[$format];

        if ($baseRef === '') {
            $this->error('The --base option is required (e.g. --base=origin/main).');
            return self::FAILURE;
        }

        try {
            // Tests (autoload-dev) would flood a merge request diagram
            $base = (new GitSourceReader($baseRef))->withoutAutoloadDev();
            $head = ($headRef !== '' ? new GitSourceReader($headRef) : new DiskSourceReader())->withoutAutoloadDev();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info('🔍 Comparing <comment>' . ($headRef ?: 'working copy') . "</comment> with <comment>{$baseRef}</comment>");

        $diff = CallDiffAnalyzer::between($base, $head);
        if ($this->option('no-polymorphism')) {
            $diff = $diff->withoutPolymorphism();
        }
        $result = $diff->analyze();

        $generator = $generatorClass::from($result['paths']);
        if ($result['nodeStatuses'] === []) {
            $this->warn('No PHP method changed.');
            // Still a diagram: a CI job posting it should not fail on an empty diff
            $generator = $generatorClass::from([['No PHP method changed']]);
        }
        $counts = array_count_values($result['nodeStatuses']);
        foreach ($counts as $status => $count) {
            $this->line("  → {$count} method(s) {$status}");
        }

        $diagram = $generator
            ->withInheritedLinks($result['inheritedLinks'])
            ->withDispatchLinks($result['dispatchLinks'])
            ->withDisplayNames($result['displayNames'])
            ->withNodeStatuses($result['nodeStatuses'])
            ->withEdgeStatuses($result['edgeStatuses'])
            ->withTitle((string) $this->option('title'))
            ->render();
        file_put_contents($output, $diagram);
        $this->info("✅ Diagram generated: <comment>{$output}</comment>");

        if ($this->option('svg')) {
            return $this->exportSvg($output, $format);
        }

        return self::SUCCESS;
    }

    private const FORMATS    = ['mermaid' => PathMermaidGenerator::class, 'plantuml' => PathUmlGenerator::class];
    private const EXTENSIONS = ['mermaid' => 'mmd', 'plantuml' => 'puml'];

    /** Renders the diagram with the format's own CLI: mermaid-cli (mmdc) or plantuml. */
    private function exportSvg(string $source, string $format): int
    {
        $svg     = preg_replace('/\.[^.\/]*$/', '', $source) . '.svg';
        $command = $format === 'mermaid'
            ? ['mmdc', '--quiet', '--input', $source, '--output', $svg]
            : ['plantuml', '-tsvg', '-pipe'];

        $process = @proc_open(
            $command,
            [0 => $format === 'mermaid' ? ['file', '/dev/null', 'r'] : ['file', $source, 'r'],
             1 => $format === 'mermaid' ? ['file', '/dev/null', 'w'] : ['file', $svg, 'w'],
             2 => ['pipe', 'w']],
            $pipes,
        );
        $install = "{$command[0]} not found: install " . ($format === 'mermaid' ? '@mermaid-js/mermaid-cli (npm)' : 'PlantUML') . ' to export an SVG.';
        if (!is_resource($process)) {
            @unlink($svg);
            $this->error($install);
            return self::FAILURE;
        }
        $stderr = stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        $code = proc_close($process);

        if ($code !== 0) {
            @unlink($svg);
            $this->error($code === 127 ? $install : "{$command[0]} failed: " . trim($stderr));
            return self::FAILURE;
        }
        $this->info("✅ SVG exported: <comment>{$svg}</comment>");

        return self::SUCCESS;
    }
}
