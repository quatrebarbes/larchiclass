<?php

namespace Quatrebarbes\Larchiclass\Analyzers;

use ReflectionClass;
use ReflectionMethod;

/**
 * Extracts Eloquent relationship definitions from a model class.
 *
 * Detection strategy (in priority order):
 *   1. Return type hint  → maps Eloquent relation class to relation kind
 *   2. Method body scan  → regex on $this->hasMany(...) / $this->belongsTo(...) etc.
 *
 * For each detected relationship we record:
 *   - kind        : hasOne | hasMany | belongsTo | belongsToMany |
 *                   hasManyThrough | hasOneThrough |
 *                   morphOne | morphMany | morphTo | morphToMany | morphedByMany
 *   - method      : the PHP method name (e.g. "posts")
 *   - related     : short class name of the related model (e.g. "Post")
 *   - relatedFqcn : fully qualified class name when resolvable, otherwise null
 */
class EloquentRelationshipExtractor
{
    protected const KINDS = [
        'hasOne', 'hasMany', 'belongsTo', 'belongsToMany', 'hasOneThrough', 'hasManyThrough',
        'morphOne', 'morphMany', 'morphTo', 'morphToMany', 'morphedByMany',
    ];

    /**
     * Extract all relationships declared directly on $fqcn (not inherited).
     *
     * @return array<int, array{kind: string, method: string, related: string, relatedFqcn: string|null}>
     */
    public function extract(string $fqcn): array
    {
        $ref           = new ReflectionClass($fqcn);
        $relationships = [];

        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            // Only methods declared on this class, not inherited
            if ($method->getDeclaringClass()->getName() !== $fqcn) {
                continue;
            }

            // Skip methods with required parameters - relation methods have none
            if ($method->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            $relationship = $this->detect($method, $ref);

            if ($relationship !== null) {
                $relationships[] = $relationship;
            }
        }

        return $relationships;
    }

    protected function detect(ReflectionMethod $method, ReflectionClass $classRef): ?array
    {
        $kind = $this->kindFromReturnType($method) ?? $this->kindFromBody($method);
        if ($kind === null) {
            return null;
        }

        // morphTo has no statically known related model
        $related = $kind === 'morphTo'
            ? ['short' => '*', 'fqcn' => null]
            : $this->extractRelatedFromBody($method, $classRef);

        return $related === null ? null : [
            'kind'        => $kind,
            'method'      => $method->getName(),
            'related'     => $related['short'],
            'relatedFqcn' => $related['fqcn'],
        ];
    }

    /** Strategy 1: return type hint (HasMany → hasMany), union types included. */
    protected function kindFromReturnType(ReflectionMethod $method): ?string
    {
        $type  = $method->getReturnType();
        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];

        foreach ($types as $t) {
            if ($t instanceof \ReflectionNamedType) {
                $kind = lcfirst($this->shortName($t->getName()));
                if (in_array($kind, self::KINDS, true)) {
                    return $kind;
                }
            }
        }

        return null;
    }

    /** Strategy 2: body scan for $this->hasMany(...) and friends. */
    protected function kindFromBody(ReflectionMethod $method): ?string
    {
        $body = $this->readMethodBody($method);
        $pattern = '/\$this\s*->\s*(' . implode('|', self::KINDS) . ')\s*\(/';

        return $body !== null && preg_match($pattern, $body, $m) ? $m[1] : null;
    }

    // -----------------------------------------------------------------------
    // Related-model extraction from method body
    // -----------------------------------------------------------------------

    protected function extractRelatedFromBody(ReflectionMethod $method, ReflectionClass $classRef): ?array
    {
        $body = $this->readMethodBody($method);
        if ($body === null) {
            return null;
        }

        // Pattern 1 - Foo::class
        if (preg_match('/([A-Za-z0-9]+)::class/', $body, $m)) {
            $shortName = $m[1];
            return [
                'short' => $shortName,
                'fqcn'  => $this->resolveClass($shortName, $classRef),
            ];
        }

        // Pattern 2 - string literal 'App\Models\Foo' or "App\Models\Foo"
        if (preg_match('/[\'"]([A-Za-z0-9\\\\]+)[\'"]/', $body, $m)) {
            $raw   = $m[1];
            $short = $this->shortName($raw);
            $fqcn  = class_exists($raw) ? $raw : $this->resolveClass($short, $classRef);
            return [
                'short' => $short,
                'fqcn'  => $fqcn,
            ];
        }

        return null;
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Read the source of a method body (between the first { and matching }).
     * Returns null if the file is not readable or the method is native.
     */
    protected function readMethodBody(ReflectionMethod $method): ?string
    {
        $file = $method->getFileName();
        if ($file === false || ! is_readable($file)) {
            return null;
        }

        $start = $method->getStartLine();
        $end   = $method->getEndLine();

        if ($start === false || $end === false) {
            return null;
        }

        $lines = file($file);
        if ($lines === false) {
            return null;
        }

        return implode('', array_slice($lines, $start - 1, $end - $start + 1));
    }

    /**
     * Try to resolve a short class name to a FQCN using:
     *   1. The namespace of the declaring class
     *   2. The use statements in the source file
     */
    protected function resolveClass(string $shortName, ReflectionClass $classRef): ?string
    {
        // Try same namespace first (most common for models)
        $candidate = $classRef->getNamespaceName() . '\\' . $shortName;
        if (class_exists($candidate)) {
            return $candidate;
        }

        // Parse use statements from the file
        $file = $classRef->getFileName();
        if ($file === false || ! is_readable($file)) {
            return null;
        }

        $source = file_get_contents($file);
        if ($source === false) {
            return null;
        }

        // Match: use Some\Namespace\ClassName; or use Some\Namespace\ClassName as Alias;
        preg_match_all(
            '/^use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m',
            $source,
            $uses,
            PREG_SET_ORDER
        );

        foreach ($uses as $use) {
            $fqcn  = $use[1];
            $alias = $use[2] ?? $this->shortName($fqcn);

            if ($alias === $shortName) {
                return $fqcn;
            }
        }

        return null;
    }

    protected function shortName(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);
        return end($parts);
    }
}
