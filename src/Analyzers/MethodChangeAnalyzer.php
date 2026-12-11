<?php

namespace Quatrebarbes\Larchiclass\Analyzers;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use Quatrebarbes\Larchiclass\Sources\SourceReader;

/**
 * Compares the methods of two versions of a project.
 *
 * A method is identified by "FQCN::method" (lowercase method name), the very
 * node name CallAnalyzer uses, and compared on a hash of its pretty-printed
 * code: formatting and comments are ignored, a changed `use` import is not
 * (names are resolved first).
 *
 * Usage:
 *   $changes = MethodChangeAnalyzer::compare(new GitSourceReader('origin/main'), new DiskSourceReader());
 *   // => ['created' => [...], 'updated' => [...], 'deleted' => [...]]
 */
class MethodChangeAnalyzer
{
    /** @return array{created: list<string>, updated: list<string>, deleted: list<string>} */
    public static function compare(SourceReader $base, SourceReader $head): array
    {
        $before = self::methods($base);
        $after  = self::methods($head);

        $updated = [];
        foreach (array_intersect_key($after, $before) as $method => $hash) {
            if ($before[$method] !== $hash) {
                $updated[] = $method;
            }
        }

        return [
            'created' => array_keys(array_diff_key($after, $before)),
            'updated' => $updated,
            'deleted' => array_keys(array_diff_key($before, $after)),
        ];
    }

    /** @return array<string, string> "FQCN::method" => hash */
    public static function methods(SourceReader $reader): array
    {
        $parser  = (new ParserFactory())->createForNewestSupportedVersion();
        $printer = new Standard();
        $methods = [];

        foreach ($reader->sourceFiles() as $file) {
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver());
            $traverser->addVisitor(new class($printer, $methods) extends NodeVisitorAbstract {
                private string $namespace = '';
                /** @var list<string> */
                private array $classes = [];

                public function __construct(private readonly Standard $printer, private array &$methods) {}

                public function enterNode(Node $node): void
                {
                    // Hashed on leave, once every child is stripped too
                    $node->setAttribute('comments', []);

                    if ($node instanceof Node\Stmt\Namespace_) {
                        $this->namespace = $node->name?->toString() ?? '';
                    }
                    if ($node instanceof Node\Stmt\ClassLike) {
                        // Same naming as CallAnalyzer::qualify()
                        $name            = $node->name?->toString() ?? 'class@anonymous';
                        $this->classes[] = $this->namespace !== '' ? $this->namespace . '\\' . $name : $name;
                    }
                }

                public function leaveNode(Node $node): void
                {
                    if ($node instanceof Node\Stmt\ClassLike) {
                        array_pop($this->classes);
                    }
                    if ($node instanceof Node\Stmt\ClassMethod && $this->classes) {
                        $key = end($this->classes) . '::' . strtolower($node->name->toString());
                        // Anonymous classes of a namespace share one name: fold their methods together
                        $this->methods[$key] = md5(($this->methods[$key] ?? '') . $this->printer->prettyPrint([$node]));
                    }
                }
            });
            $traverser->traverse($parser->parse($reader->read($file)) ?? []);
        }

        return $methods;
    }
}
