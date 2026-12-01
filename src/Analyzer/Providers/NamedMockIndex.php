<?php

declare(strict_types=1);

namespace AlfredBez\MagoMockery\Analyzer\Providers;

use FilesystemIterator;
use Mago\Sdk\Analyzer\BeforeAnalysisContext;
use Mago\Sdk\Analyzer\BeforeAnalysisHook;
use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\MetadataFlags;
use Mago\Sdk\Span;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Throwable;
use UnexpectedValueException;

use function array_chunk;
use function array_key_exists;
use function array_keys;
use function array_pop;
use function count;
use function dirname;
use function file_get_contents;
use function get_declared_classes;
use function get_declared_interfaces;
use function get_declared_traits;
use function get_defined_functions;
use function getcwd;
use function glob;
use function is_dir;
use function is_file;
use function ltrim;
use function realpath;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function stripos;
use function strtolower;

/**
 * Lazily indexes `namedMock()` targets for `fetchMock()` calls by exact call span,
 * supporting enclosing callable scopes (closures/arrow functions), trait lifecycle
 * hooks (`setUp`, `#[Before]`, `startMockery`, `mockeryTestSetUp`) with override
 * and `insteadof` awareness, and branch dominance before shadowing lifecycle aliases.
 *
 * Indexing runs on demand only when an unresolved literal `fetchMock()` call is
 * actually encountered, streaming candidate files one at a time without requesting
 * whole-codebase CST snapshots over IPC.
 *
 * @phpstan-import-type TargetSet from NamedMockFileParser
 * @phpstan-import-type FetchRecord from NamedMockFileParser
 * @phpstan-import-type ParsedFileResult from NamedMockFileParser
 *
 * @internal
 */
final class NamedMockIndex implements BeforeAnalysisHook
{
    private const MAX_CODEBASE_CLASS_QUERY = 2000;
    private const METADATA_CHUNK_SIZE = 256;

    private const SKIPPED_DIRECTORIES = [
        'vendor' => true,
        '.git' => true,
        'node_modules' => true,
        '.corpus-cache' => true,
        'var' => true,
        'cache' => true,
        'storage' => true,
        'build' => true,
        'dist' => true,
    ];

    private const SKIPPED_CLASS_PREFIXES = [
        'mockery\\',
        'phpunit\\',
        'sebastianbergmann\\',
        'composer\\',
        'hamcrest\\',
        'psr\\',
        'symfony\\polyfill\\',
    ];

    /** @var ?array<string, true> */
    private static ?array $internalClasses = null;

    /** @var ?array<string, true> */
    private static ?array $internalFunctions = null;

    private bool $indexed = false;

    /** @var array<string, FetchRecord> */
    private array $fetchRecordsByKey = [];

    /** @var array<string, true> */
    private array $ambiguousKeys = [];

    /** @var array<string, array<string, array<string, ?TargetSet>>> traitLower => methodLower => aliasName => targets */
    private array $traitLifecycle = [];

    /** @var array<string, list<string>> */
    private array $traitParents = [];

    /** @var array<string, array<string, true>> */
    private array $traitDeclaredMethods = [];

    /** @var array<string, array<string, array<string, true>>> traitLower => excludedTraitLower => methodLower => true */
    private array $traitExcludedMethods = [];

    public function beforeAnalysis(BeforeAnalysisContext $context): void
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->indexed = false;
        $this->fetchRecordsByKey = [];
        $this->ambiguousKeys = [];
        $this->traitLifecycle = [];
        $this->traitParents = [];
        $this->traitDeclaredMethods = [];
        $this->traitExcludedMethods = [];
    }

    /**
     * Indexes a single in-memory source string directly (useful for isolated unit checks).
     */
    public function indexSource(string $contents): void
    {
        $this->indexed = true;
        $this->mergeParsedFile(NamedMockFileParser::parse($contents, true));
    }

    /**
     * @return ?TargetSet
     */
    public function targetsForFetch(Span $span, string $name, ?Codebase $codebase = null): ?array
    {
        $sets = $this->targetSetsForFetch($span, $name, $codebase);
        if ($sets === null || count($sets) !== 1) {
            return null;
        }

        return $sets[0];
    }

    /**
     * @return ?non-empty-list<TargetSet>
     */
    public function targetSetsForFetch(Span $span, string $name, ?Codebase $codebase = null): ?array
    {
        if (!$this->indexed && $codebase !== null) {
            $this->buildIndex($codebase);
        }

        $key = $span->start . ':' . $span->end . "\0" . $name;
        if (isset($this->ambiguousKeys[$key]) || !isset($this->fetchRecordsByKey[$key])) {
            return null;
        }

        $record = $this->fetchRecordsByKey[$key];
        if ($record['unresolved']) {
            return null;
        }

        $sets = $record['localSets'];
        if (!$record['dominated'] && $record['usedTraits'] !== []) {
            $overridden = [];
            foreach ($record['overriddenMethods'] as $methodLower) {
                $overridden[$methodLower] = true;
            }
            $excluded = [];
            foreach ($record['excludedTraitMethods'] as $traitLower => $methods) {
                foreach ($methods as $methodLower) {
                    $excluded[$traitLower][$methodLower] = true;
                }
            }

            $traitSets = $this->collectTraitLifecycleTargets($record['usedTraits'], $name, $overridden, $excluded);
            if ($traitSets === null) {
                return null;
            }
            foreach ($traitSets as $set) {
                $sets[] = $set;
            }
        }

        $unique = NamedMockFileParser::dedupeTargetSets($sets);

        return $unique !== [] ? $unique : null;
    }

    private function buildIndex(Codebase $codebase): void
    {
        try {
            if (!$codebase->classLikeExists('Mockery') && !$codebase->functionExists('namedMock')) {
                $this->indexed = true;

                return;
            }

            $cwd = getcwd();
            $baseDir = $cwd !== false ? $cwd : '.';

            /** @var array<string, true> $scannedFiles */
            $scannedFiles = [];

            foreach ($this->discoverCandidateFiles($codebase, $baseDir) as $path) {
                $real = realpath($path);
                $canonical = $real !== false ? $real : $path;
                if (isset($scannedFiles[$canonical])) {
                    continue;
                }

                $contents = @file_get_contents($canonical);
                if ($contents === false || stripos($contents, 'fetchMock') === false) {
                    unset($contents);
                    continue;
                }

                $scannedFiles[$canonical] = true;
                $this->mergeParsedFile(NamedMockFileParser::parse($contents, true));
                unset($contents);
            }

            $this->resolveReferencedTraits($codebase, $baseDir, $scannedFiles);
            $this->indexed = true;
        } catch (Throwable $error) {
            $this->reset();
            throw $error;
        }
    }

    /**
     * Discovers user PHP files without loading all class metadata into memory on large repositories.
     *
     * @return iterable<string>
     */
    private function discoverCandidateFiles(Codebase $codebase, string $baseDir): iterable
    {
        $internalClasses = self::getInternalClassMap();
        $candidateClasses = [];
        foreach ($codebase->getClassLikeNames() as $name) {
            $lower = strtolower($name);
            if (isset($internalClasses[$lower]) || self::isSkippedVendorClass($lower)) {
                continue;
            }
            $candidateClasses[] = $name;
        }

        if (count($candidateClasses) <= self::MAX_CODEBASE_CLASS_QUERY) {
            yield from $this->discoverFilesFromCodebase($codebase, $candidateClasses, $baseDir);

            return;
        }

        $scanRoot = $this->detectProjectRoot($baseDir);
        yield from $this->streamPhpFilesUnder($scanRoot);
    }

    /**
     * @param list<string> $classNames
     * @return iterable<string>
     */
    private function discoverFilesFromCodebase(Codebase $codebase, array $classNames, string $baseDir): iterable
    {
        /** @var array<string, true> $seenFiles */
        $seenFiles = [];
        /** @var array<string, true> $seenDirs */
        $seenDirs = [];

        foreach (array_chunk($classNames, self::METADATA_CHUNK_SIZE) as $chunk) {
            foreach ($codebase->getMultipleClassLikes($chunk) as $meta) {
                if ($meta === null || !$meta->flags->contains(MetadataFlags::USER_DEFINED)) {
                    continue;
                }
                $logical = $meta->location->file;
                if ($logical === null || self::isVendorPath($logical)) {
                    continue;
                }
                $resolved = self::resolveFilePath($logical, $baseDir);
                if ($resolved !== null && !isset($seenFiles[$resolved])) {
                    $seenFiles[$resolved] = true;
                    $seenDirs[dirname($resolved)] = true;
                    yield $resolved;
                }
            }
        }

        $internalFunctions = self::getInternalFunctionMap();
        $candidateFunctions = [];
        foreach ($codebase->getFunctionNames() as $name) {
            if (!isset($internalFunctions[strtolower($name)])) {
                $candidateFunctions[] = $name;
            }
        }

        foreach (array_chunk($candidateFunctions, self::METADATA_CHUNK_SIZE) as $chunk) {
            foreach ($codebase->getMultipleFunctions($chunk) as $meta) {
                if ($meta === null || !$meta->flags->contains(MetadataFlags::USER_DEFINED)) {
                    continue;
                }
                $logical = $meta->location->file;
                if ($logical === null || self::isVendorPath($logical)) {
                    continue;
                }
                $resolved = self::resolveFilePath($logical, $baseDir);
                if ($resolved !== null && !isset($seenFiles[$resolved])) {
                    $seenFiles[$resolved] = true;
                    $seenDirs[dirname($resolved)] = true;
                    yield $resolved;
                }
            }
        }

        // Include sibling PHP files in discovered user directories so top-level scripts without
        // class/function declarations are still found without scanning unrelated workspace trees.
        foreach (array_keys($seenDirs) as $dir) {
            $siblings = glob($dir . '/*.php');
            if ($siblings === false) {
                continue;
            }
            foreach ($siblings as $sibling) {
                if (!isset($seenFiles[$sibling]) && is_file($sibling)) {
                    $seenFiles[$sibling] = true;
                    yield $sibling;
                }
            }
        }
    }

    /**
     * @return iterable<string>
     */
    private function streamPhpFilesUnder(string $rootDir): iterable
    {
        if (!is_dir($rootDir)) {
            return;
        }

        try {
            $dirIterator = new RecursiveDirectoryIterator($rootDir, FilesystemIterator::SKIP_DOTS);
            $filtered = new RecursiveCallbackFilterIterator(
                $dirIterator,
                static function (mixed $file): bool {
                    if (!$file instanceof SplFileInfo) {
                        return false;
                    }
                    if ($file->isDir()) {
                        return !isset(self::SKIPPED_DIRECTORIES[$file->getFilename()]);
                    }

                    return str_ends_with($file->getFilename(), '.php');
                },
            );
            $iterator = new RecursiveIteratorIterator($filtered, RecursiveIteratorIterator::LEAVES_ONLY);
        } catch (UnexpectedValueException) {
            return;
        }

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                yield $file->getPathname();
            }
        }
    }

    /**
     * Loads only the trait files actually referenced by classes that call `fetchMock()`,
     * following transitive trait-use parents via BFS.
     *
     * @param array<string, true> $scannedFiles
     */
    private function resolveReferencedTraits(Codebase $codebase, string $baseDir, array &$scannedFiles): void
    {
        /** @var list<string> $queue */
        $queue = [];
        foreach ($this->fetchRecordsByKey as $record) {
            if ($record['dominated']) {
                continue;
            }
            foreach ($record['usedTraits'] as $traitLower) {
                $queue[] = $traitLower;
            }
        }

        /** @var array<string, true> $visited */
        $visited = [];
        while (($traitLower = array_pop($queue)) !== null) {
            if (isset($visited[$traitLower])) {
                continue;
            }
            $visited[$traitLower] = true;

            if (!isset($this->traitDeclaredMethods[$traitLower]) && !isset($this->traitParents[$traitLower])) {
                $meta = $codebase->getTrait($traitLower);
                $logical = $meta?->location->file;
                if ($logical !== null) {
                    $resolved = self::resolveFilePath($logical, $baseDir);
                    if ($resolved !== null) {
                        $real = realpath($resolved);
                        $canonical = $real !== false ? $real : $resolved;
                        if (!isset($scannedFiles[$canonical])) {
                            $scannedFiles[$canonical] = true;
                            $contents = @file_get_contents($canonical);
                            if ($contents !== false) {
                                $this->mergeParsedFile(NamedMockFileParser::parse($contents, false));
                                unset($contents);
                            }
                        }
                    }
                }
            }

            foreach ($this->traitParents[$traitLower] ?? [] as $parentTrait) {
                if (!isset($visited[$parentTrait])) {
                    $queue[] = $parentTrait;
                }
            }
        }
    }

    /**
     * @param ParsedFileResult $parsed
     */
    private function mergeParsedFile(array $parsed): void
    {
        foreach ($parsed['ambiguousKeys'] as $key => $_) {
            $this->ambiguousKeys[$key] = true;
            unset($this->fetchRecordsByKey[$key]);
        }

        foreach ($parsed['fetchRecords'] as $key => $record) {
            if (isset($this->ambiguousKeys[$key])) {
                continue;
            }
            if (array_key_exists($key, $this->fetchRecordsByKey)) {
                if ($this->fetchRecordsByKey[$key] !== $record) {
                    $this->ambiguousKeys[$key] = true;
                    unset($this->fetchRecordsByKey[$key]);
                }
                continue;
            }
            $this->fetchRecordsByKey[$key] = $record;
        }

        foreach ($parsed['traits'] as $traitLower => $info) {
            foreach ($info['declaredMethods'] as $methodLower => $_) {
                $this->traitDeclaredMethods[$traitLower][$methodLower] = true;
            }
            if ($info['parents'] !== []) {
                $merged = [];
                foreach ($this->traitParents[$traitLower] ?? [] as $p) {
                    $merged[$p] = true;
                }
                foreach ($info['parents'] as $p) {
                    $merged[$p] = true;
                }
                $this->traitParents[$traitLower] = array_keys($merged);
            }
            foreach ($info['excludedMethods'] as $exclTrait => $methods) {
                foreach ($methods as $methodLower => $_) {
                    $this->traitExcludedMethods[$traitLower][$exclTrait][$methodLower] = true;
                }
            }
            foreach ($info['lifecycle'] as $methodLower => $aliasMap) {
                $this->traitLifecycle[$traitLower][$methodLower] ??= [];
                foreach ($aliasMap as $aliasName => $resolved) {
                    if (array_key_exists($aliasName, $this->traitLifecycle[$traitLower][$methodLower])) {
                        if ($this->traitLifecycle[$traitLower][$methodLower][$aliasName] !== $resolved) {
                            $this->traitLifecycle[$traitLower][$methodLower][$aliasName] = null;
                        }
                    } else {
                        $this->traitLifecycle[$traitLower][$methodLower][$aliasName] = $resolved;
                    }
                }
            }
        }
    }

    /**
     * @param list<string> $initialTraits
     * @param array<string, true> $overriddenMethods
     * @param array<string, array<string, true>> $excludedTraitMethods
     * @return ?list<TargetSet> Null indicates an ambiguous/unresolvable trait lifecycle registration.
     */
    private function collectTraitLifecycleTargets(
        array $initialTraits,
        string $aliasName,
        array $overriddenMethods,
        array $excludedTraitMethods,
    ): ?array {
        $sets = [];
        $visited = [];
        /** @var list<array{trait: string, overridden: array<string, true>, excluded: array<string, array<string, true>>}> $queue */
        $queue = [];
        foreach ($initialTraits as $traitLower) {
            $queue[] = ['trait' => $traitLower, 'overridden' => $overriddenMethods, 'excluded' => $excludedTraitMethods];
        }

        while (($frame = array_pop($queue)) !== null) {
            $traitLower = $frame['trait'];
            if (isset($visited[$traitLower])) {
                continue;
            }
            $visited[$traitLower] = true;

            foreach ($this->traitLifecycle[$traitLower] ?? [] as $methodLower => $aliasMap) {
                if (isset($frame['overridden'][$methodLower]) || isset($frame['excluded'][$traitLower][$methodLower])) {
                    continue;
                }
                if (array_key_exists($aliasName, $aliasMap)) {
                    $targets = $aliasMap[$aliasName];
                    if ($targets === null) {
                        return null;
                    }
                    $sets[] = $targets;
                }
            }

            $nextOverridden = $frame['overridden'];
            foreach ($this->traitDeclaredMethods[$traitLower] ?? [] as $declaredLower => $_) {
                $nextOverridden[$declaredLower] = true;
            }
            $nextExcluded = $frame['excluded'];
            foreach ($this->traitExcludedMethods[$traitLower] ?? [] as $exclTrait => $methods) {
                foreach ($methods as $methodLower => $_) {
                    $nextExcluded[$exclTrait][$methodLower] = true;
                }
            }

            foreach ($this->traitParents[$traitLower] ?? [] as $parentTrait) {
                if (!isset($visited[$parentTrait])) {
                    $queue[] = ['trait' => $parentTrait, 'overridden' => $nextOverridden, 'excluded' => $nextExcluded];
                }
            }
        }

        return $sets;
    }

    private function detectProjectRoot(string $baseDir): string
    {
        $dir = $baseDir;
        for ($depth = 0; $depth < 4; ++$depth) {
            if (is_file($dir . '/composer.json') || is_file($dir . '/mago.toml')) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }

        return $baseDir;
    }

    private static function resolveFilePath(string $logicalFile, string $baseDir): ?string
    {
        if (is_file($logicalFile)) {
            return $logicalFile;
        }

        $relative = ltrim(str_replace('\\', '/', $logicalFile), '/');
        $dir = $baseDir;
        for ($depth = 0; $depth < 4; ++$depth) {
            $candidate = $dir . '/' . $relative;
            if (is_file($candidate)) {
                return $candidate;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }

        return null;
    }

    /**
     * @return array<string, true>
     */
    private static function getInternalClassMap(): array
    {
        if (self::$internalClasses !== null) {
            return self::$internalClasses;
        }

        $map = [];
        foreach ([get_declared_classes(), get_declared_interfaces(), get_declared_traits()] as $list) {
            foreach ($list as $name) {
                if ((new ReflectionClass($name))->isInternal()) {
                    $map[strtolower($name)] = true;
                }
            }
        }

        return self::$internalClasses = $map;
    }

    /**
     * @return array<string, true>
     */
    private static function getInternalFunctionMap(): array
    {
        if (self::$internalFunctions !== null) {
            return self::$internalFunctions;
        }

        $map = [];
        foreach (get_defined_functions()['internal'] as $name) {
            $map[strtolower($name)] = true;
        }

        return self::$internalFunctions = $map;
    }

    private static function isSkippedVendorClass(string $lower): bool
    {
        if ($lower === 'mockery') {
            return true;
        }
        foreach (self::SKIPPED_CLASS_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function isVendorPath(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);

        return str_starts_with($normalized, 'vendor/') || str_contains($normalized, '/vendor/');
    }
}
