<?php

namespace Quatrebarbes\Larchiclass\Commands;

use Illuminate\Console\Command;
use Quatrebarbes\Larchiclass\Analyzers\CallDiffAnalyzer;
use Quatrebarbes\Larchiclass\Generators\PathUmlGenerator;
use Quatrebarbes\Larchiclass\Sources\DiskSourceReader;
use Quatrebarbes\Larchiclass\Sources\GitSourceReader;

class LarchiDiffCommand extends Command
{
    protected $signature = 'larchi:diff
        {--base= : Git ref to compare with (e.g. origin/main, a commit SHA)}
        {--head= : Git ref of the new version (default: the working copy, uncommitted changes included)}
        {--output=larchi-diff.puml : Output file path}
        {--title= : Diagram title (e.g. the merge request title)}
        {--no-polymorphism : Ignore calls typed on an interface or parent class that may land in a method at runtime}';

    protected $description = 'Diagram the call paths impacted by the methods created, updated or deleted since a git ref.';

    public function handle(): int
    {
        $baseRef = (string) $this->option('base');
        $headRef = (string) $this->option('head');
        $output  = $this->option('output');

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

        $generator = PathUmlGenerator::from($result['paths']);
        if ($result['nodeStatuses'] === []) {
            $this->warn('No PHP method changed.');
            // Still a diagram: a CI job posting it should not fail on an empty diff
            $generator = PathUmlGenerator::from([['No PHP method changed']]);
        }
        $counts = array_count_values($result['nodeStatuses']);
        foreach ($counts as $status => $count) {
            $this->line("  → {$count} method(s) {$status}");
        }

        $uml = $generator
            ->withInheritedLinks($result['inheritedLinks'])
            ->withDispatchLinks($result['dispatchLinks'])
            ->withDisplayNames($result['displayNames'])
            ->withNodeStatuses($result['nodeStatuses'])
            ->withEdgeStatuses($result['edgeStatuses'])
            ->withTitle((string) $this->option('title'))
            ->render();
        file_put_contents($output, $uml);
        $this->info("✅ Diagram generated: <comment>{$output}</comment>");

        return self::SUCCESS;
    }
}
