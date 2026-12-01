<?php

declare(strict_types=1);

namespace AlfredBez\MagoMockery\Analyzer\Providers;

use PhpToken;

use function array_key_exists;
use function array_keys;
use function array_pop;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function ksort;
use function ltrim;
use function sort;
use function str_ends_with;
use function str_replace;
use function stripcslashes;
use function stripos;
use function strlen;
use function strtolower;
use function substr;

/**
 * Lightweight PHP tokenizer-based parser that extracts `namedMock()` registrations,
 * `fetchMock()` call spans with branch-dominance state, and trait lifecycle structure
 * from a single PHP source string without requiring Mago CST IPC snapshots.
 *
 * @phpstan-type TargetSet non-empty-list<string>
 * @phpstan-type AliasState array{dominated: bool, sets: list<TargetSet>, unresolved: bool}
 * @phpstan-type ScopeState array<string, AliasState>
 * @phpstan-type FetchRecord array{
 *     localSets: list<TargetSet>,
 *     dominated: bool,
 *     unresolved: bool,
 *     usedTraits: list<string>,
 *     overriddenMethods: list<string>,
 *     excludedTraitMethods: array<string, list<string>>
 * }
 * @phpstan-type ClassContext array{
 *     lifecycle: array<string, ?TargetSet>,
 *     usedTraits: list<string>,
 *     overriddenMethods: list<string>,
 *     excludedTraitMethods: array<string, list<string>>
 * }
 * @phpstan-type ImportMap array{
 *     namespace: string,
 *     classes: array<string, string>,
 *     functions: array<string, string>
 * }
 * @phpstan-type ParsedTraitInfo array{
 *     declaredMethods: array<string, true>,
 *     parents: list<string>,
 *     excludedMethods: array<string, array<string, true>>,
 *     lifecycle: array<string, array<string, ?TargetSet>>
 * }
 * @phpstan-type ParsedFileResult array{
 *     fetchRecords: array<string, FetchRecord>,
 *     ambiguousKeys: array<string, true>,
 *     traits: array<string, ParsedTraitInfo>
 * }
 *
 * @internal
 */
final class NamedMockFileParser
{
    private const LIFECYCLE_METHODS = [
        'setup' => true,
        'startmockery' => true,
        'mockerytestsetup' => true,
    ];

    private const MODIFIER_TOKENS = [
        T_PUBLIC => true,
        T_PROTECTED => true,
        T_PRIVATE => true,
        T_STATIC => true,
        T_FINAL => true,
        T_ABSTRACT => true,
        T_READONLY => true,
    ];

    private const SHORT_CIRCUIT_TOKENS = [
        T_BOOLEAN_AND => true,
        T_BOOLEAN_OR => true,
        T_LOGICAL_AND => true,
        T_LOGICAL_OR => true,
        T_COALESCE => true,
    ];

    /** @var list<PhpToken> */
    private array $tokens;

    private int $count;

    /** @var array<int, int> */
    private array $close;

    /** @var array<int, int> */
    private array $open;

    /** @var array<string, FetchRecord> */
    private array $fetchRecords = [];

    /** @var array<string, true> */
    private array $ambiguousKeys = [];

    /** @var array<string, ParsedTraitInfo> */
    private array $traits = [];

    /**
     * @param list<PhpToken> $tokens
     * @param array<int, int> $close
     * @param array<int, int> $open
     */
    private function __construct(
        array $tokens,
        array $close,
        array $open,
        private readonly bool $collectFetches,
    ) {
        $this->tokens = $tokens;
        $this->count = count($tokens);
        $this->close = $close;
        $this->open = $open;
    }

    /**
     * @return ParsedFileResult
     */
    public static function parse(string $contents, bool $collectFetches = true): array
    {
        $hasFetch = $collectFetches && stripos($contents, 'fetchMock') !== false;
        $hasNamed = stripos($contents, 'namedMock') !== false;
        $hasTrait = stripos($contents, 'trait') !== false;

        if (!$hasFetch && !$hasNamed && !$hasTrait) {
            return ['fetchRecords' => [], 'ambiguousKeys' => [], 'traits' => []];
        }

        $rawTokens = PhpToken::tokenize($contents);
        $tokens = [];
        foreach ($rawTokens as $tok) {
            if (
                $tok->id === T_WHITESPACE
                || $tok->id === T_COMMENT
                || $tok->id === T_DOC_COMMENT
                || $tok->id === T_OPEN_TAG
                || $tok->id === T_INLINE_HTML
            ) {
                continue;
            }
            $tokens[] = $tok;
        }

        [$close, $open] = self::buildBracketMaps($tokens);
        $parser = new self($tokens, $close, $open, $hasFetch);
        $parser->parseTopLevel();

        return [
            'fetchRecords' => $parser->fetchRecords,
            'ambiguousKeys' => $parser->ambiguousKeys,
            'traits' => $parser->traits,
        ];
    }

    /**
     * @param list<TargetSet> $sets
     * @return list<TargetSet>
     */
    public static function dedupeTargetSets(array $sets): array
    {
        $unique = [];
        foreach ($sets as $set) {
            $normalized = [];
            foreach ($set as $name) {
                $normalized[] = strtolower($name);
            }
            sort($normalized);
            $sig = implode("\0", $normalized);
            if (!isset($unique[$sig])) {
                $unique[$sig] = $set;
            }
        }

        return array_values($unique);
    }

    private function parseTopLevel(): void
    {
        $imports = ['namespace' => '', 'classes' => [], 'functions' => []];
        /** @var ScopeState $topState */
        $topState = [];
        $this->walkBlock(0, $this->count, $topState, $imports, null, true);
    }

    /**
     * @param ScopeState $state
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkBlock(
        int $start,
        int $end,
        array &$state,
        array &$imports,
        ?array $classCtx,
        bool $isTopLevel,
    ): void {
        $i = $start;
        while ($i < $end) {
            $tok = $this->tokens[$i];
            if ($tok->text === ';' || $tok->id === T_CLOSE_TAG) {
                ++$i;
                continue;
            }

            if ($isTopLevel && $tok->id === T_NAMESPACE && $i + 1 < $end && $this->tokens[$i + 1]->id !== T_NS_SEPARATOR) {
                $i = $this->handleNamespace($i, $end, $state, $imports);
                continue;
            }

            if ($isTopLevel && $tok->id === T_USE && $i + 1 < $end && $this->tokens[$i + 1]->text !== '(') {
                $i = $this->parseFileUse($i + 1, $end, $imports);
                continue;
            }

            $declIdx = $this->skipAttributesAndModifiers($i, $end);
            if ($declIdx < $end) {
                $declTok = $this->tokens[$declIdx];
                if (
                    $declTok->id === T_CLASS
                    || $declTok->id === T_TRAIT
                    || $declTok->id === T_ENUM
                    || $declTok->id === T_INTERFACE
                ) {
                    $i = $this->parseClassLike($declIdx, $end, $imports);
                    continue;
                }

                if ($declTok->id === T_FUNCTION && $this->isNamedFunctionDecl($declIdx, $end)) {
                    $i = $this->parseNamedFunction($declIdx, $end, $imports);
                    continue;
                }
            }

            $i = $this->walkStatement($i, $end, $state, $imports, $classCtx);
        }
    }

    /**
     * @param ScopeState $topState
     * @param ImportMap $imports
     */
    private function handleNamespace(int $start, int $end, array &$topState, array &$imports): int
    {
        $i = $start + 1;
        $ns = '';
        if ($i < $end && TraitMockTokenScope::isNameToken($this->tokens[$i])) {
            $ns = ltrim($this->tokens[$i]->text, '\\');
            ++$i;
        }
        $imports = ['namespace' => $ns, 'classes' => [], 'functions' => []];

        while ($i < $end && $this->tokens[$i]->text !== ';' && $this->tokens[$i]->text !== '{') {
            ++$i;
        }
        if ($i < $end && $this->tokens[$i]->text === '{') {
            $blockEnd = $this->closeOf($i);
            $this->walkBlock($i + 1, $blockEnd, $topState, $imports, null, true);

            return $blockEnd + 1;
        }

        return $i < $end ? $i + 1 : $end;
    }

    /**
     * @param ImportMap $imports
     */
    private function parseFileUse(int $i, int $limit, array &$imports): int
    {
        $kind = 'class';
        if ($i < $limit && $this->tokens[$i]->id === T_FUNCTION) {
            $kind = 'function';
            ++$i;
        } elseif ($i < $limit && $this->tokens[$i]->id === T_CONST) {
            $kind = 'const';
            ++$i;
        }

        $prefix = '';
        while ($i < $limit && $this->tokens[$i]->text !== ';') {
            if ($this->tokens[$i]->text === '}') {
                $prefix = '';
                ++$i;
                continue;
            }

            $entryKind = $kind;
            if ($this->tokens[$i]->id === T_FUNCTION) {
                $entryKind = 'function';
                ++$i;
            } elseif ($this->tokens[$i]->id === T_CONST) {
                $entryKind = 'const';
                ++$i;
            }

            if ($i >= $limit || !TraitMockTokenScope::isNameToken($this->tokens[$i])) {
                ++$i;
                continue;
            }

            $name = ltrim($this->tokens[$i]->text, '\\');
            ++$i;
            if ($i + 1 < $limit && $this->tokens[$i]->id === T_NS_SEPARATOR && $this->tokens[$i + 1]->text === '{') {
                $prefix = $name . '\\';
                $i += 2;
                continue;
            }
            if ($i < $limit && $this->tokens[$i]->text === '{') {
                $prefix = $name . '\\';
                ++$i;
                continue;
            }

            $fqn = $prefix . $name;
            $alias = self::shortName($fqn);
            if ($i + 1 < $limit && $this->tokens[$i]->id === T_AS && TraitMockTokenScope::isNameToken($this->tokens[$i + 1])) {
                $alias = $this->tokens[$i + 1]->text;
                $i += 2;
            }

            if ($entryKind === 'class') {
                $imports['classes'][strtolower($alias)] = ltrim($fqn, '\\');
            } elseif ($entryKind === 'function') {
                $imports['functions'][strtolower($alias)] = ltrim($fqn, '\\');
            }

            if ($i < $limit && $this->tokens[$i]->text === '}') {
                $prefix = '';
                ++$i;
            } elseif ($i < $limit && $this->tokens[$i]->text === ',') {
                ++$i;
            }
        }

        return $i < $limit ? $i + 1 : $limit;
    }

    /**
     * @param ImportMap $imports
     */
    private function parseNamedFunction(int $fnIdx, int $limit, array $imports): int
    {
        $i = $fnIdx + 1;
        while ($i < $limit && $this->tokens[$i]->text !== '{' && $this->tokens[$i]->text !== ';') {
            $i = isset($this->close[$i]) ? $this->close[$i] + 1 : $i + 1;
        }
        if ($i >= $limit || $this->tokens[$i]->text === ';') {
            return $i < $limit ? $i + 1 : $limit;
        }

        $bodyEnd = $this->closeOf($i);
        if ($this->collectFetches) {
            /** @var ScopeState $fnState */
            $fnState = [];
            $this->walkBlock($i + 1, $bodyEnd, $fnState, $imports, null, false);
        }

        return $bodyEnd + 1;
    }

    /**
     * @param ImportMap $imports
     */
    private function parseClassLike(int $kwIdx, int $limit, array $imports, bool $isAnonymous = false): int
    {
        $kwId = $this->tokens[$kwIdx]->id;
        $isTrait = $kwId === T_TRAIT;
        $shortName = null;

        $i = $kwIdx + 1;
        if (!$isAnonymous && $i < $limit && $this->tokens[$i]->id === T_STRING) {
            $shortName = $this->tokens[$i]->text;
            ++$i;
        }

        while ($i < $limit && $this->tokens[$i]->text !== '{') {
            $i = isset($this->close[$i]) ? $this->close[$i] + 1 : $i + 1;
        }
        if ($i >= $limit) {
            return $limit;
        }

        $bodyStart = $i + 1;
        $bodyEnd = $this->closeOf($i);

        if ($kwId === T_INTERFACE) {
            return $bodyEnd + 1;
        }

        $fqcn = $shortName !== null
            ? ($imports['namespace'] !== '' ? $imports['namespace'] . '\\' . $shortName : $shortName)
            : null;

        $usedTraits = [];
        $excludedTraitMethods = [];
        $declaredMethods = [];
        /** @var list<array{nameLower: string, isLifecycle: bool, bodyStart: int, bodyEnd: int}> $methods */
        $methods = [];

        $m = $bodyStart;
        while ($m < $bodyEnd) {
            $tok = $this->tokens[$m];
            if ($tok->text === ';') {
                ++$m;
                continue;
            }

            if ($tok->id === T_USE) {
                $m = $this->parseTraitUse($m + 1, $bodyEnd, $imports, $usedTraits, $excludedTraitMethods);
                continue;
            }

            $hasBeforeAttr = false;
            $scan = $m;
            while ($scan < $bodyEnd) {
                if ($this->tokens[$scan]->id === T_ATTRIBUTE) {
                    $attrClose = $this->closeOf($scan);
                    if ($this->attributeListHasBefore($scan + 1, $attrClose, $imports)) {
                        $hasBeforeAttr = true;
                    }
                    $scan = $attrClose + 1;
                    continue;
                }
                if (isset(self::MODIFIER_TOKENS[$this->tokens[$scan]->id])) {
                    ++$scan;
                    continue;
                }
                break;
            }

            if ($scan < $bodyEnd && $this->tokens[$scan]->id === T_FUNCTION) {
                $nameIdx = $scan + 1;
                if ($nameIdx < $bodyEnd && $this->tokens[$nameIdx]->text === '&') {
                    ++$nameIdx;
                }
                $methodName = ($nameIdx < $bodyEnd && (TraitMockTokenScope::isNameToken($this->tokens[$nameIdx]) || TraitMockTokenScope::isKeywordIdentifier($this->tokens[$nameIdx])))
                    ? $this->tokens[$nameIdx]->text
                    : null;

                $k = $nameIdx + 1;
                while ($k < $bodyEnd && $this->tokens[$k]->text !== '{' && $this->tokens[$k]->text !== ';') {
                    $k = isset($this->close[$k]) ? $this->close[$k] + 1 : $k + 1;
                }

                if ($methodName !== null) {
                    $methodLower = strtolower($methodName);
                    $declaredMethods[$methodLower] = true;
                    if ($k < $bodyEnd && $this->tokens[$k]->text === '{') {
                        $mBodyEnd = $this->closeOf($k);
                        $methods[] = [
                            'nameLower' => $methodLower,
                            'isLifecycle' => $hasBeforeAttr || isset(self::LIFECYCLE_METHODS[$methodLower]),
                            'bodyStart' => $k + 1,
                            'bodyEnd' => $mBodyEnd,
                        ];
                        $m = $mBodyEnd + 1;
                        continue;
                    }
                }

                $m = $k < $bodyEnd ? $k + 1 : $bodyEnd;
                continue;
            }

            // Skip properties, constants, enum cases.
            while ($m < $bodyEnd) {
                $t = $this->tokens[$m];
                if ($t->text === ';') {
                    ++$m;
                    break;
                }
                if ($t->text === '{') {
                    $m = $this->closeOf($m) + 1;
                    break;
                }
                $m = isset($this->close[$m]) ? $this->close[$m] + 1 : $m + 1;
            }
        }

        /** @var array<string, ?TargetSet> $classLifecycle */
        $classLifecycle = [];
        /** @var array<string, array<string, ?TargetSet>> $traitLifecycleByMethod */
        $traitLifecycleByMethod = [];

        foreach ($methods as $method) {
            if (!$method['isLifecycle']) {
                continue;
            }
            $methodEntries = $this->collectLifecycleNamedMocks($method['bodyStart'], $method['bodyEnd'], $imports);
            foreach ($methodEntries as [$aliasName, $resolved]) {
                self::recordLifecycleEntry($classLifecycle, $aliasName, $resolved);
                if ($isTrait && $fqcn !== null) {
                    $traitLifecycleByMethod[$method['nameLower']] ??= [];
                    self::recordLifecycleEntry($traitLifecycleByMethod[$method['nameLower']], $aliasName, $resolved);
                }
            }
        }

        $usedTraitsList = array_keys($usedTraits);
        sort($usedTraitsList);

        $excludedList = [];
        foreach ($excludedTraitMethods as $traitLower => $methodSet) {
            $list = array_keys($methodSet);
            sort($list);
            $excludedList[$traitLower] = $list;
        }
        ksort($excludedList);

        $overriddenList = array_keys($declaredMethods);
        sort($overriddenList);

        if ($isTrait && $fqcn !== null) {
            $traitLower = strtolower($fqcn);
            if (!isset($this->traits[$traitLower])) {
                $this->traits[$traitLower] = [
                    'declaredMethods' => [],
                    'parents' => [],
                    'excludedMethods' => [],
                    'lifecycle' => [],
                ];
            }
            foreach ($declaredMethods as $mLower => $_) {
                $this->traits[$traitLower]['declaredMethods'][$mLower] = true;
            }
            $mergedParents = [];
            foreach ($this->traits[$traitLower]['parents'] as $p) {
                $mergedParents[$p] = true;
            }
            foreach ($usedTraitsList as $p) {
                $mergedParents[$p] = true;
            }
            $this->traits[$traitLower]['parents'] = array_keys($mergedParents);

            foreach ($excludedTraitMethods as $exclTrait => $methodSet) {
                foreach ($methodSet as $mLower => $_) {
                    $this->traits[$traitLower]['excludedMethods'][$exclTrait][$mLower] = true;
                }
            }
            foreach ($traitLifecycleByMethod as $mLower => $aliasMap) {
                $this->traits[$traitLower]['lifecycle'][$mLower] ??= [];
                foreach ($aliasMap as $aliasName => $resolved) {
                    self::recordLifecycleEntry($this->traits[$traitLower]['lifecycle'][$mLower], $aliasName, $resolved);
                }
            }
        }

        if ($this->collectFetches) {
            $classCtx = [
                'lifecycle' => $classLifecycle,
                'usedTraits' => $usedTraitsList,
                'overriddenMethods' => $overriddenList,
                'excludedTraitMethods' => $excludedList,
            ];

            foreach ($methods as $method) {
                /** @var ScopeState $methodState */
                $methodState = [];
                $this->walkBlock($method['bodyStart'], $method['bodyEnd'], $methodState, $imports, $classCtx, false);
            }
        }

        return $bodyEnd + 1;
    }

    /**
     * Collects direct `namedMock()` registrations inside a lifecycle method body,
     * excluding calls nested inside closures, arrow functions, or anonymous classes.
     *
     * @param ImportMap $imports
     * @return list<array{0: string, 1: ?TargetSet}>
     */
    private function collectLifecycleNamedMocks(int $start, int $end, array $imports): array
    {
        $entries = [];
        for ($i = $start; $i < $end; ++$i) {
            $tok = $this->tokens[$i];
            if ($tok->id === T_NEW && $i + 1 < $end && $this->tokens[$i + 1]->id === T_CLASS) {
                $i = $this->skipAnonymousClass($i + 1, $end) - 1;
                continue;
            }
            if ($tok->id === T_FUNCTION && !TraitMockTokenScope::isMemberAccess($this->tokens, $i) && !$this->isNamedArgumentLabel($i, $end)) {
                $i = $this->skipClosure($i, $end) - 1;
                continue;
            }
            if ($tok->id === T_FN && !TraitMockTokenScope::isMemberAccess($this->tokens, $i) && !$this->isNamedArgumentLabel($i, $end)) {
                $i = $this->skipArrowFunction($i, $end) - 1;
                continue;
            }

            $named = $this->matchNamedMockCallAt($i, $end, $imports);
            if ($named !== null) {
                $entries[] = [$named['alias'], $named['targets']];
                $i = $named['afterIdx'] - 1;
            }
        }

        return $entries;
    }

    /**
     * @param ScopeState $state
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkStatement(
        int $start,
        int $limit,
        array &$state,
        array $imports,
        ?array $classCtx,
    ): int {
        $tok = $this->tokens[$start];

        if ($tok->text === '{') {
            $blockEnd = $this->closeOf($start);
            $this->walkBlock($start + 1, $blockEnd, $state, $imports, $classCtx, false);

            return $blockEnd + 1;
        }

        if ($tok->id === T_IF) {
            return $this->walkIfStatement($start, $limit, $state, $imports, $classCtx);
        }

        if ($tok->id === T_TRY) {
            return $this->walkTryStatement($start, $limit, $state, $imports, $classCtx);
        }

        if ($tok->id === T_FOR || $tok->id === T_FOREACH || $tok->id === T_WHILE || $tok->id === T_SWITCH) {
            return $this->walkLoopOrSwitchStatement($start, $limit, $state, $imports, $classCtx);
        }

        if ($tok->id === T_DO) {
            return $this->walkDoWhileStatement($start, $limit, $state, $imports, $classCtx);
        }

        if ($tok->id === T_DECLARE) {
            $i = $start + 1;
            if ($i < $limit && $this->tokens[$i]->text === '(') {
                $i = $this->closeOf($i) + 1;
            }
            if ($i < $limit && $this->tokens[$i]->text === '{') {
                $blockEnd = $this->closeOf($i);
                $this->walkBlock($i + 1, $blockEnd, $state, $imports, $classCtx, false);

                return $blockEnd + 1;
            }

            return $this->scanToStatementEnd($i, $limit);
        }

        // Skip goto labels (`label:`).
        if ($tok->id === T_STRING && $start + 1 < $limit && $this->tokens[$start + 1]->text === ':') {
            return $start + 2;
        }

        $stmtEnd = $this->scanToStatementEnd($start, $limit);
        $exprEnd = ($stmtEnd > $start && ($this->tokens[$stmtEnd - 1]->text === ';' || $this->tokens[$stmtEnd - 1]->id === T_CLOSE_TAG))
            ? $stmtEnd - 1
            : $stmtEnd;

        $this->walkExpression($start, $exprEnd, $state, $imports, $classCtx, true);

        return $stmtEnd;
    }

    /**
     * @param ScopeState $state
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkIfStatement(
        int $start,
        int $limit,
        array &$state,
        array $imports,
        ?array $classCtx,
    ): int {
        $before = $state;
        $i = $start + 1;
        if ($i < $limit && $this->tokens[$i]->text === '(') {
            $condClose = $this->closeOf($i);
            $condState = $before;
            $this->walkExpression($i + 1, $condClose, $condState, $imports, $classCtx, false);
            $state = self::joinConditionalState($state, $condState);
            $i = $condClose + 1;
        }

        if ($i < $limit && $this->tokens[$i]->text === ':') {
            $endIf = $this->findColonBlockEnd($i + 1, $limit, [T_ENDIF]);
            $branchState = $before;
            $cur = $i + 1;
            while ($cur < $endIf) {
                $t = $this->tokens[$cur];
                if ($t->id === T_ELSEIF) {
                    $state = self::joinConditionalState($state, $branchState);
                    $branchState = $before;
                    ++$cur;
                    if ($cur < $endIf && $this->tokens[$cur]->text === '(') {
                        $cClose = $this->closeOf($cur);
                        $cState = $before;
                        $this->walkExpression($cur + 1, $cClose, $cState, $imports, $classCtx, false);
                        $state = self::joinConditionalState($state, $cState);
                        $cur = $cClose + 1;
                    }
                    if ($cur < $endIf && $this->tokens[$cur]->text === ':') {
                        ++$cur;
                    }
                    continue;
                }
                if ($t->id === T_ELSE) {
                    $state = self::joinConditionalState($state, $branchState);
                    $branchState = $before;
                    ++$cur;
                    if ($cur < $endIf && $this->tokens[$cur]->text === ':') {
                        ++$cur;
                    }
                    continue;
                }
                $cur = $this->walkStatement($cur, $endIf, $branchState, $imports, $classCtx);
            }
            $state = self::joinConditionalState($state, $branchState);

            return $this->scanToStatementEnd($endIf + 1, $limit);
        }

        $branchState = $before;
        if ($i < $limit) {
            $i = $this->walkStatement($i, $limit, $branchState, $imports, $classCtx);
            $state = self::joinConditionalState($state, $branchState);
        }

        while ($i < $limit) {
            if ($this->tokens[$i]->id === T_ELSEIF) {
                ++$i;
                if ($i < $limit && $this->tokens[$i]->text === '(') {
                    $cClose = $this->closeOf($i);
                    $cState = $before;
                    $this->walkExpression($i + 1, $cClose, $cState, $imports, $classCtx, false);
                    $state = self::joinConditionalState($state, $cState);
                    $i = $cClose + 1;
                }
                $branchState = $before;
                if ($i < $limit) {
                    $i = $this->walkStatement($i, $limit, $branchState, $imports, $classCtx);
                    $state = self::joinConditionalState($state, $branchState);
                }
                continue;
            }
            if ($this->tokens[$i]->id === T_ELSE) {
                $branchState = $before;
                $i = $this->walkStatement($i + 1, $limit, $branchState, $imports, $classCtx);
                $state = self::joinConditionalState($state, $branchState);
            }
            break;
        }

        return $i;
    }

    /**
     * @param ScopeState $state
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkTryStatement(
        int $start,
        int $limit,
        array &$state,
        array $imports,
        ?array $classCtx,
    ): int {
        $before = $state;
        $i = $start + 1;
        if ($i < $limit && $this->tokens[$i]->text === '{') {
            $tryEnd = $this->closeOf($i);
            $tryState = $before;
            $this->walkBlock($i + 1, $tryEnd, $tryState, $imports, $classCtx, false);
            $state = self::joinConditionalState($state, $tryState);
            $i = $tryEnd + 1;
        }

        while ($i < $limit && ($this->tokens[$i]->id === T_CATCH || $this->tokens[$i]->id === T_FINALLY)) {
            ++$i;
            if ($i < $limit && $this->tokens[$i]->text === '(') {
                $i = $this->closeOf($i) + 1;
            }
            if ($i < $limit && $this->tokens[$i]->text === '{') {
                $clauseEnd = $this->closeOf($i);
                $clauseState = $before;
                $this->walkBlock($i + 1, $clauseEnd, $clauseState, $imports, $classCtx, false);
                $state = self::joinConditionalState($state, $clauseState);
                $i = $clauseEnd + 1;
                continue;
            }
            break;
        }

        return $i;
    }

    /**
     * @param ScopeState $state
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkLoopOrSwitchStatement(
        int $start,
        int $limit,
        array &$state,
        array $imports,
        ?array $classCtx,
    ): int {
        $kwId = $this->tokens[$start]->id;
        $before = $state;
        $i = $start + 1;
        if ($i < $limit && $this->tokens[$i]->text === '(') {
            $hdrClose = $this->closeOf($i);
            $hdrState = $before;
            $this->walkExpression($i + 1, $hdrClose, $hdrState, $imports, $classCtx, false);
            $state = self::joinConditionalState($state, $hdrState);
            $i = $hdrClose + 1;
        }

        if ($i < $limit && $this->tokens[$i]->text === ':') {
            $endTok = match ($kwId) {
                T_FOR => T_ENDFOR,
                T_FOREACH => T_ENDFOREACH,
                T_WHILE => T_ENDWHILE,
                default => T_ENDSWITCH,
            };
            $endIdx = $this->findColonBlockEnd($i + 1, $limit, [$endTok]);
            $bodyState = $before;
            if ($kwId === T_SWITCH) {
                $this->walkSwitchBody($i + 1, $endIdx, $before, $state, $imports, $classCtx);
            } else {
                $this->walkBlock($i + 1, $endIdx, $bodyState, $imports, $classCtx, false);
                $state = self::joinConditionalState($state, $bodyState);
            }

            return $this->scanToStatementEnd($endIdx + 1, $limit);
        }

        if ($kwId === T_SWITCH && $i < $limit && $this->tokens[$i]->text === '{') {
            $swEnd = $this->closeOf($i);
            $this->walkSwitchBody($i + 1, $swEnd, $before, $state, $imports, $classCtx);

            return $swEnd + 1;
        }

        $bodyState = $before;
        if ($i < $limit) {
            $i = $this->walkStatement($i, $limit, $bodyState, $imports, $classCtx);
            $state = self::joinConditionalState($state, $bodyState);
        }

        return $i;
    }

    /**
     * @param ScopeState $before
     * @param ScopeState $state
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkSwitchBody(
        int $start,
        int $end,
        array $before,
        array &$state,
        array $imports,
        ?array $classCtx,
    ): void {
        $caseState = $before;
        $i = $start;
        while ($i < $end) {
            $tok = $this->tokens[$i];
            if ($tok->id === T_CASE || $tok->id === T_DEFAULT) {
                $state = self::joinConditionalState($state, $caseState);
                $caseState = $before;
                ++$i;
                $exprStart = $i;
                while ($i < $end && $this->tokens[$i]->text !== ':' && $this->tokens[$i]->text !== ';') {
                    $i = isset($this->close[$i]) ? $this->close[$i] + 1 : $i + 1;
                }
                if ($i > $exprStart) {
                    $this->walkExpression($exprStart, $i, $caseState, $imports, $classCtx, false);
                }
                if ($i < $end) {
                    ++$i;
                }
                continue;
            }
            $i = $this->walkStatement($i, $end, $caseState, $imports, $classCtx);
        }
        $state = self::joinConditionalState($state, $caseState);
    }

    /**
     * @param ScopeState $state
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkDoWhileStatement(
        int $start,
        int $limit,
        array &$state,
        array $imports,
        ?array $classCtx,
    ): int {
        $before = $state;
        $bodyState = $before;
        $i = $this->walkStatement($start + 1, $limit, $bodyState, $imports, $classCtx);
        $state = self::joinConditionalState($state, $bodyState);

        if ($i < $limit && $this->tokens[$i]->id === T_WHILE) {
            ++$i;
            if ($i < $limit && $this->tokens[$i]->text === '(') {
                $condClose = $this->closeOf($i);
                $condState = $before;
                $this->walkExpression($i + 1, $condClose, $condState, $imports, $classCtx, false);
                $state = self::joinConditionalState($state, $condState);
                $i = $condClose + 1;
            }

            return $this->scanToStatementEnd($i, $limit);
        }

        return $i;
    }

    /**
     * Walks an expression range left-to-right, tracking whether sub-expressions execute
     * unconditionally relative to the enclosing statement so short-circuit operators,
     * ternaries, `??=`, `?->`, and `match` arms never mark aliases as dominating.
     *
     * @param ScopeState $state
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkExpression(
        int $start,
        int $end,
        array &$state,
        array $imports,
        ?array $classCtx,
        bool $unconditional,
    ): void {
        if ($start >= $end) {
            return;
        }

        $effectiveUnconditional = $unconditional;
        $inNullsafeChain = false;

        for ($i = $start; $i < $end; ++$i) {
            $tok = $this->tokens[$i];

            if ($tok->id === T_NEW && $i + 1 < $end && $this->tokens[$i + 1]->id === T_CLASS) {
                $ctorEnd = $i + 2;
                if ($ctorEnd < $end && $this->tokens[$ctorEnd]->text === '(') {
                    $parenClose = $this->closeOf($ctorEnd);
                    $this->walkExpression($ctorEnd + 1, $parenClose, $state, $imports, $classCtx, $effectiveUnconditional && !$inNullsafeChain);
                }
                $i = $this->parseClassLike($i + 1, $end, $imports, true) - 1;
                continue;
            }

            if ($tok->id === T_FUNCTION && !TraitMockTokenScope::isMemberAccess($this->tokens, $i) && !$this->isNamedArgumentLabel($i, $end)) {
                $i = $this->walkClosure($i, $end, $state, $imports, $classCtx) - 1;
                continue;
            }

            if ($tok->id === T_FN && !TraitMockTokenScope::isMemberAccess($this->tokens, $i) && !$this->isNamedArgumentLabel($i, $end)) {
                $i = $this->walkArrowFunction($i, $end, $state, $imports, $classCtx) - 1;
                continue;
            }

            if ($tok->id === T_MATCH && !TraitMockTokenScope::isMemberAccess($this->tokens, $i) && !$this->isNamedArgumentLabel($i, $end)) {
                $i = $this->walkMatchExpression($i, $end, $state, $imports, $classCtx, $effectiveUnconditional && !$inNullsafeChain) - 1;
                continue;
            }

            if (isset(self::SHORT_CIRCUIT_TOKENS[$tok->id]) || $tok->id === T_COALESCE_EQUAL || $tok->text === '?') {
                $effectiveUnconditional = false;
                $inNullsafeChain = false;
                continue;
            }

            if ($tok->id === T_NULLSAFE_OBJECT_OPERATOR) {
                $inNullsafeChain = true;
                continue;
            }

            if ($tok->text === ',' || $tok->text === ';' || $tok->text === ':') {
                $inNullsafeChain = false;
                if ($tok->text === ',' && $unconditional) {
                    $effectiveUnconditional = true;
                }
                continue;
            }

            $curUnconditional = $effectiveUnconditional && !$inNullsafeChain;

            $named = $this->matchNamedMockCallAt($i, $end, $imports);
            if ($named !== null) {
                // Walk arguments first in case nested calls exist inside arguments.
                $this->walkExpression($named['argsStart'], $named['argsEnd'], $state, $imports, $classCtx, $curUnconditional);
                $this->applyNamedMockToState($state, $named['alias'], $named['targets'], $curUnconditional);
                $i = $named['afterIdx'] - 1;
                continue;
            }

            if ($this->collectFetches) {
                $fetch = $this->matchFetchMockCallAt($i, $end, $imports);
                if ($fetch !== null) {
                    $this->walkExpression($fetch['argsStart'], $fetch['argsEnd'], $state, $imports, $classCtx, $curUnconditional);
                    $this->recordFetchCall($fetch['spanStart'], $fetch['spanEnd'], $fetch['alias'], $state, $classCtx);
                    $i = $fetch['afterIdx'] - 1;
                    continue;
                }
            }

            if ($tok->text === '(' || $tok->text === '[') {
                $closeIdx = $this->closeOf($i);
                $this->walkExpression($i + 1, $closeIdx, $state, $imports, $classCtx, $curUnconditional);
                $i = $closeIdx;
                continue;
            }

            if ($tok->id === T_ATTRIBUTE) {
                $i = $this->closeOf($i);
                continue;
            }
        }
    }

    /**
     * @param ScopeState $outerState
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkClosure(
        int $fnIdx,
        int $limit,
        array $outerState,
        array $imports,
        ?array $classCtx,
    ): int {
        $i = $fnIdx + 1;
        while ($i < $limit && $this->tokens[$i]->text !== '{') {
            $i = isset($this->close[$i]) ? $this->close[$i] + 1 : $i + 1;
        }
        if ($i >= $limit) {
            return $limit;
        }
        $bodyEnd = $this->closeOf($i);
        if ($this->collectFetches) {
            $closureState = $outerState;
            $this->walkBlock($i + 1, $bodyEnd, $closureState, $imports, $classCtx, false);
        }

        return $bodyEnd + 1;
    }

    /**
     * @param ScopeState $outerState
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkArrowFunction(
        int $fnIdx,
        int $limit,
        array $outerState,
        array $imports,
        ?array $classCtx,
    ): int {
        $i = $fnIdx + 1;
        while ($i < $limit && $this->tokens[$i]->id !== T_DOUBLE_ARROW) {
            $i = isset($this->close[$i]) ? $this->close[$i] + 1 : $i + 1;
        }
        if ($i >= $limit) {
            return $limit;
        }
        $bodyStart = $i + 1;
        $bodyEnd = $this->findArrowBodyEnd($bodyStart, $limit);
        if ($this->collectFetches) {
            $arrowState = $outerState;
            $this->walkExpression($bodyStart, $bodyEnd, $arrowState, $imports, $classCtx, false);
        }

        return $bodyEnd;
    }

    /**
     * @param ScopeState $state
     * @param ImportMap $imports
     * @param ?ClassContext $classCtx
     */
    private function walkMatchExpression(
        int $matchIdx,
        int $limit,
        array &$state,
        array $imports,
        ?array $classCtx,
        bool $unconditional,
    ): int {
        $i = $matchIdx + 1;
        if ($i < $limit && $this->tokens[$i]->text === '(') {
            $subjClose = $this->closeOf($i);
            $this->walkExpression($i + 1, $subjClose, $state, $imports, $classCtx, $unconditional);
            $i = $subjClose + 1;
        }
        if ($i >= $limit || $this->tokens[$i]->text !== '{') {
            return $i;
        }
        $bodyEnd = $this->closeOf($i);
        $before = $state;
        $arms = $this->splitTopLevel($i + 1, $bodyEnd, ',');
        foreach ($arms as [$armStart, $armEnd]) {
            $armState = $before;
            $this->walkExpression($armStart, $armEnd, $armState, $imports, $classCtx, false);
            $state = self::joinConditionalState($state, $armState);
        }

        return $bodyEnd + 1;
    }

    /**
     * @param ImportMap $imports
     * @return ?array{alias: string, targets: ?TargetSet, argsStart: int, argsEnd: int, afterIdx: int}
     */
    private function matchNamedMockCallAt(int $idx, int $limit, array $imports): ?array
    {
        $tok = $this->tokens[$idx];
        if (!TraitMockTokenScope::isNameToken($tok)) {
            return null;
        }

        $openParen = null;
        if (
            $idx + 3 < $limit
            && $this->tokens[$idx + 1]->id === T_DOUBLE_COLON
            && strtolower($this->tokens[$idx + 2]->text) === 'namedmock'
            && $this->tokens[$idx + 3]->text === '('
            && !TraitMockTokenScope::isMemberAccess($this->tokens, $idx)
        ) {
            $resolved = strtolower(TraitMockTokenScope::resolveClassName($tok, $imports));
            if ($resolved !== 'mockery') {
                return null;
            }
            $openParen = $idx + 3;
        } elseif (
            $idx + 1 < $limit
            && $this->tokens[$idx + 1]->text === '('
            && !TraitMockTokenScope::isMemberAccess($this->tokens, $idx)
        ) {
            $resolvedFn = $this->resolveFunctionName($tok, $imports);
            if (strtolower(ltrim($resolvedFn, '\\')) !== 'namedmock') {
                return null;
            }
            $openParen = $idx + 1;
        }

        if ($openParen === null) {
            return null;
        }

        $closeParen = $this->closeOf($openParen);
        $args = $this->splitPositionalArguments($openParen + 1, $closeParen);
        if (!isset($args[0])) {
            return null;
        }

        $alias = $this->extractLiteralString($args[0][0], $args[0][1]);
        if ($alias === null || $alias === '') {
            return null;
        }

        $targets = [];
        for ($a = 1, $total = count($args); $a < $total; ++$a) {
            $strVal = $this->evaluateStaticStringExpression($args[$a][0], $args[$a][1], $imports);
            if ($strVal !== null && $strVal !== '') {
                foreach (MockTypeFactory::extractClassesFromSpec($strVal) as $candidate) {
                    $targets[strtolower($candidate)] = $candidate;
                }
            }
        }

        return [
            'alias' => $alias,
            'targets' => $targets !== [] ? array_values($targets) : null,
            'argsStart' => $openParen + 1,
            'argsEnd' => $closeParen,
            'afterIdx' => $closeParen + 1,
        ];
    }

    /**
     * Matches `Mockery::fetchMock(...)` or `$container->fetchMock(...)` at the `::` or `->` / `?->` operator
     * (or at the static receiver class token for `Mockery::fetchMock`), computing exact Mago call span offsets.
     *
     * @param ImportMap $imports
     * @return ?array{alias: string, spanStart: int, spanEnd: int, argsStart: int, argsEnd: int, afterIdx: int}
     */
    private function matchFetchMockCallAt(int $idx, int $limit, array $imports): ?array
    {
        $tok = $this->tokens[$idx];
        if (
            $tok->id !== T_DOUBLE_COLON
            && $tok->id !== T_OBJECT_OPERATOR
            && $tok->id !== T_NULLSAFE_OBJECT_OPERATOR
        ) {
            return null;
        }

        if ($idx + 2 >= $limit || strtolower($this->tokens[$idx + 1]->text) !== 'fetchmock' || $this->tokens[$idx + 2]->text !== '(') {
            return null;
        }

        if ($tok->id === T_DOUBLE_COLON) {
            if ($idx === 0 || !TraitMockTokenScope::isNameToken($this->tokens[$idx - 1])) {
                return null;
            }
            $resolved = strtolower(TraitMockTokenScope::resolveClassName($this->tokens[$idx - 1], $imports));
            if ($resolved !== 'mockery') {
                return null;
            }
            $receiverStartIdx = $idx - 1;
        } else {
            $receiverStartIdx = $this->findCallReceiverStart($idx);
        }

        $openParen = $idx + 2;
        $closeParen = $this->closeOf($openParen);
        $argRange = $this->findFetchArgumentRange($openParen + 1, $closeParen);
        if ($argRange === null) {
            return null;
        }

        $alias = $this->extractLiteralString($argRange[0], $argRange[1]);
        if ($alias === null || $alias === '') {
            return null;
        }

        return [
            'alias' => $alias,
            'spanStart' => $this->tokens[$receiverStartIdx]->pos,
            'spanEnd' => $this->tokens[$closeParen]->pos + strlen($this->tokens[$closeParen]->text),
            'argsStart' => $openParen + 1,
            'argsEnd' => $closeParen,
            'afterIdx' => $closeParen + 1,
        ];
    }

    private function findCallReceiverStart(int $opIdx): int
    {
        $i = $opIdx - 1;
        while ($i >= 0) {
            $tok = $this->tokens[$i];
            if ($tok->text === ')' || $tok->text === ']') {
                $openIdx = $this->open[$i] ?? $i;
                $prev = $openIdx - 1;
                if (
                    $prev >= 0
                    && (
                        $this->tokens[$prev]->id === T_VARIABLE
                        || $this->tokens[$prev]->text === ')'
                        || $this->tokens[$prev]->text === ']'
                        || TraitMockTokenScope::isNameToken($this->tokens[$prev])
                        || (
                            TraitMockTokenScope::isKeywordIdentifier($this->tokens[$prev])
                            && TraitMockTokenScope::isMemberAccess($this->tokens, $prev)
                        )
                    )
                ) {
                    $i = $prev;
                    continue;
                }

                return $openIdx;
            }

            if (
                $tok->id === T_VARIABLE
                || $tok->id === T_STATIC
                || TraitMockTokenScope::isNameToken($tok)
                || (TraitMockTokenScope::isKeywordIdentifier($tok) && TraitMockTokenScope::isMemberAccess($this->tokens, $i))
            ) {
                if (
                    $i >= 2
                    && (
                        $this->tokens[$i - 1]->id === T_OBJECT_OPERATOR
                        || $this->tokens[$i - 1]->id === T_NULLSAFE_OBJECT_OPERATOR
                        || $this->tokens[$i - 1]->id === T_DOUBLE_COLON
                    )
                ) {
                    $i -= 2;
                    continue;
                }

                return $i;
            }

            return $i + 1;
        }

        return 0;
    }

    /**
     * @param ScopeState $state
     * @param ?TargetSet $targets
     */
    private function applyNamedMockToState(array &$state, string $alias, ?array $targets, bool $unconditional): void
    {
        if ($unconditional) {
            $state[$alias] = [
                'dominated' => true,
                'sets' => $targets !== null ? [$targets] : [],
                'unresolved' => $targets === null,
            ];

            return;
        }

        $existing = $state[$alias] ?? ['dominated' => false, 'sets' => [], 'unresolved' => false];
        if ($targets === null) {
            $existing['unresolved'] = true;
        } else {
            $existing['sets'][] = $targets;
        }
        $state[$alias] = $existing;
    }

    /**
     * @param ScopeState $state
     * @param ?ClassContext $classCtx
     */
    private function recordFetchCall(
        int $spanStart,
        int $spanEnd,
        string $fetchName,
        array $state,
        ?array $classCtx,
    ): void {
        $key = $spanStart . ':' . $spanEnd . "\0" . $fetchName;
        if (isset($this->ambiguousKeys[$key])) {
            return;
        }

        $entry = $state[$fetchName] ?? null;
        $localSets = $entry !== null ? $entry['sets'] : [];
        $dominated = $entry !== null && $entry['dominated'];
        $unresolved = $entry !== null && $entry['unresolved'];

        $usedTraits = [];
        $overriddenMethods = [];
        $excludedTraitMethods = [];

        if (!$dominated && $classCtx !== null) {
            if (array_key_exists($fetchName, $classCtx['lifecycle'])) {
                $lifecycleTargets = $classCtx['lifecycle'][$fetchName];
                if ($lifecycleTargets === null) {
                    $unresolved = true;
                } else {
                    $localSets[] = $lifecycleTargets;
                }
            }
            $usedTraits = $classCtx['usedTraits'];
            $overriddenMethods = $classCtx['overriddenMethods'];
            $excludedTraitMethods = $classCtx['excludedTraitMethods'];
        }

        $record = [
            'localSets' => self::dedupeTargetSets($localSets),
            'dominated' => $dominated,
            'unresolved' => $unresolved,
            'usedTraits' => $usedTraits,
            'overriddenMethods' => $overriddenMethods,
            'excludedTraitMethods' => $excludedTraitMethods,
        ];

        if (array_key_exists($key, $this->fetchRecords)) {
            if ($this->fetchRecords[$key] !== $record) {
                $this->ambiguousKeys[$key] = true;
                unset($this->fetchRecords[$key]);
            }

            return;
        }

        $this->fetchRecords[$key] = $record;
    }

    /**
     * @param ScopeState $base
     * @param ScopeState $branch
     * @return ScopeState
     */
    private static function joinConditionalState(array $base, array $branch): array
    {
        foreach ($branch as $alias => $branchEntry) {
            if (!isset($base[$alias])) {
                $base[$alias] = [
                    'dominated' => false,
                    'sets' => $branchEntry['sets'],
                    'unresolved' => $branchEntry['unresolved'],
                ];
                continue;
            }
            if ($base[$alias] === $branchEntry) {
                continue;
            }
            $sets = $base[$alias]['sets'];
            foreach ($branchEntry['sets'] as $set) {
                $sets[] = $set;
            }
            $base[$alias] = [
                'dominated' => $base[$alias]['dominated'],
                'sets' => $sets,
                'unresolved' => $base[$alias]['unresolved'] || $branchEntry['unresolved'],
            ];
        }

        return $base;
    }

    /**
     * @param array<string, ?TargetSet> $table
     * @param ?TargetSet $resolved
     */
    private static function recordLifecycleEntry(array &$table, string $aliasName, ?array $resolved): void
    {
        if (array_key_exists($aliasName, $table)) {
            if ($table[$aliasName] !== $resolved) {
                $table[$aliasName] = null;
            }

            return;
        }

        $table[$aliasName] = $resolved;
    }

    /**
     * @param ImportMap $imports
     * @param array<string, true> $usedTraits
     * @param array<string, array<string, true>> $excludedTraitMethods
     */
    private function parseTraitUse(
        int $i,
        int $limit,
        array $imports,
        array &$usedTraits,
        array &$excludedTraitMethods,
    ): int {
        while ($i < $limit && $this->tokens[$i]->text !== ';' && $this->tokens[$i]->text !== '{') {
            if (TraitMockTokenScope::isNameToken($this->tokens[$i])) {
                $fqcn = TraitMockTokenScope::resolveClassName($this->tokens[$i], $imports);
                $usedTraits[strtolower($fqcn)] = true;
            }
            ++$i;
        }

        if ($i < $limit && $this->tokens[$i]->text === '{') {
            $blockEnd = $this->closeOf($i);
            $k = $i + 1;
            while ($k < $blockEnd) {
                $stmtEnd = $this->scanToStatementEnd($k, $blockEnd);
                $insteadOfIdx = null;
                for ($s = $k; $s < $stmtEnd; ++$s) {
                    if ($this->tokens[$s]->id === T_INSTEADOF) {
                        $insteadOfIdx = $s;
                        break;
                    }
                }
                if ($insteadOfIdx !== null) {
                    $methodName = null;
                    for ($s = $k; $s < $insteadOfIdx; ++$s) {
                        if ($this->tokens[$s]->id === T_DOUBLE_COLON && $s + 1 < $insteadOfIdx) {
                            $methodName = $this->tokens[$s + 1]->text;
                        }
                    }
                    if ($methodName !== null) {
                        $methodLower = strtolower($methodName);
                        for ($s = $insteadOfIdx + 1; $s < $stmtEnd; ++$s) {
                            if (TraitMockTokenScope::isNameToken($this->tokens[$s])) {
                                $exclFqcn = TraitMockTokenScope::resolveClassName($this->tokens[$s], $imports);
                                $excludedTraitMethods[strtolower($exclFqcn)][$methodLower] = true;
                            }
                        }
                    }
                }
                $k = $stmtEnd;
            }

            return $blockEnd + 1;
        }

        return $i < $limit ? $i + 1 : $limit;
    }

    /**
     * @param ImportMap $imports
     */
    private function attributeListHasBefore(int $start, int $end, array $imports): bool
    {
        foreach ($this->splitTopLevel($start, $end, ',') as [$aStart, $aEnd]) {
            if ($aStart < $aEnd && TraitMockTokenScope::isNameToken($this->tokens[$aStart])) {
                $resolved = strtolower(TraitMockTokenScope::resolveClassName($this->tokens[$aStart], $imports));
                if ($resolved === 'phpunit\\framework\\attributes\\before' || $resolved === 'before' || str_ends_with($resolved, '\\before')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return ?array{0: int, 1: int}
     */
    private function findFetchArgumentRange(int $start, int $end): ?array
    {
        foreach ($this->splitTopLevel($start, $end, ',') as [$aStart, $aEnd]) {
            if ($aStart >= $aEnd) {
                continue;
            }
            if (
                $aStart + 1 < $aEnd
                && (TraitMockTokenScope::isNameToken($this->tokens[$aStart]) || TraitMockTokenScope::isKeywordIdentifier($this->tokens[$aStart]))
                && $this->tokens[$aStart + 1]->text === ':'
            ) {
                $label = $this->tokens[$aStart]->text;
                if ($label === 'name' || $label === 'reference') {
                    return [$aStart + 2, $aEnd];
                }
                continue;
            }

            return [$aStart, $aEnd];
        }

        return null;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function splitPositionalArguments(int $start, int $end): array
    {
        $positional = [];
        foreach ($this->splitTopLevel($start, $end, ',') as [$aStart, $aEnd]) {
            if ($aStart >= $aEnd) {
                continue;
            }
            if (
                $aStart + 1 < $aEnd
                && (TraitMockTokenScope::isNameToken($this->tokens[$aStart]) || TraitMockTokenScope::isKeywordIdentifier($this->tokens[$aStart]))
                && $this->tokens[$aStart + 1]->text === ':'
            ) {
                continue;
            }
            $positional[] = [$aStart, $aEnd];
        }

        return $positional;
    }

    /**
     * @param ImportMap $imports
     */
    private function evaluateStaticStringExpression(int $start, int $end, array $imports): ?string
    {
        [$start, $end] = $this->stripOuterParens($start, $end);
        if ($start >= $end) {
            return null;
        }

        $concatParts = $this->splitTopLevel($start, $end, '.');
        if (count($concatParts) > 1) {
            $combined = '';
            foreach ($concatParts as [$pStart, $pEnd]) {
                $part = $this->evaluateStaticStringExpression($pStart, $pEnd, $imports);
                if ($part === null) {
                    return null;
                }
                $combined .= $part;
            }

            return $combined;
        }

        if (
            $end - $start === 3
            && TraitMockTokenScope::isNameToken($this->tokens[$start])
            && $this->tokens[$start + 1]->id === T_DOUBLE_COLON
            && strtolower($this->tokens[$start + 2]->text) === 'class'
        ) {
            return ltrim(TraitMockTokenScope::resolveClassName($this->tokens[$start], $imports), '\\');
        }

        return $this->extractLiteralString($start, $end);
    }

    private function extractLiteralString(int $start, int $end): ?string
    {
        [$start, $end] = $this->stripOuterParens($start, $end);
        if ($end - $start !== 1) {
            return null;
        }
        $tok = $this->tokens[$start];
        if ($tok->id !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }

        $text = $tok->text;
        $len = strlen($text);
        if ($len < 2) {
            return null;
        }

        $quote = $text[0];
        $inner = substr($text, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
        }
        if ($quote === '"') {
            return stripcslashes($inner);
        }

        return null;
    }

    /**
     * @param ImportMap $imports
     */
    private function resolveFunctionName(PhpToken $token, array $imports): string
    {
        if ($token->id === T_NAME_FULLY_QUALIFIED) {
            return ltrim($token->text, '\\');
        }
        if ($token->id === T_STRING) {
            return $imports['functions'][strtolower($token->text)] ?? $token->text;
        }

        return ltrim($token->text, '\\');
    }

    private function skipAttributesAndModifiers(int $i, int $limit): int
    {
        while ($i < $limit) {
            if ($this->tokens[$i]->id === T_ATTRIBUTE) {
                $i = $this->closeOf($i) + 1;
                continue;
            }
            if (isset(self::MODIFIER_TOKENS[$this->tokens[$i]->id])) {
                ++$i;
                continue;
            }
            break;
        }

        return $i;
    }

    private function isNamedArgumentLabel(int $idx, int $limit): bool
    {
        return $idx + 1 < $limit && $this->tokens[$idx + 1]->text === ':';
    }

    private function isNamedFunctionDecl(int $fnIdx, int $limit): bool
    {
        $j = $fnIdx + 1;
        if ($j < $limit && $this->tokens[$j]->text === '&') {
            ++$j;
        }

        return $j < $limit && $this->tokens[$j]->text !== '(';
    }

    private function skipAnonymousClass(int $classIdx, int $limit): int
    {
        $i = $classIdx + 1;
        while ($i < $limit && $this->tokens[$i]->text !== '{') {
            $i = isset($this->close[$i]) ? $this->close[$i] + 1 : $i + 1;
        }

        return $i < $limit ? $this->closeOf($i) + 1 : $limit;
    }

    private function skipClosure(int $fnIdx, int $limit): int
    {
        $i = $fnIdx + 1;
        while ($i < $limit && $this->tokens[$i]->text !== '{') {
            $i = isset($this->close[$i]) ? $this->close[$i] + 1 : $i + 1;
        }

        return $i < $limit ? $this->closeOf($i) + 1 : $limit;
    }

    private function skipArrowFunction(int $fnIdx, int $limit): int
    {
        $i = $fnIdx + 1;
        while ($i < $limit && $this->tokens[$i]->id !== T_DOUBLE_ARROW) {
            $i = isset($this->close[$i]) ? $this->close[$i] + 1 : $i + 1;
        }

        return $i < $limit ? $this->findArrowBodyEnd($i + 1, $limit) : $limit;
    }

    private function findArrowBodyEnd(int $start, int $limit): int
    {
        for ($i = $start; $i < $limit; ++$i) {
            $t = $this->tokens[$i]->text;
            if ($t === ';' || $t === ',' || $t === ')' || $t === ']' || $t === '}') {
                return $i;
            }
            if (isset($this->close[$i])) {
                $i = $this->close[$i];
            }
        }

        return $limit;
    }

    private function scanToStatementEnd(int $start, int $limit): int
    {
        for ($i = $start; $i < $limit; ++$i) {
            $tok = $this->tokens[$i];
            if ($tok->text === ';' || $tok->id === T_CLOSE_TAG) {
                return $i + 1;
            }
            if (isset($this->close[$i])) {
                $i = $this->close[$i];
            }
        }

        return $limit;
    }

    /**
     * @param list<int> $stopTokens
     */
    private function findColonBlockEnd(int $start, int $limit, array $stopTokens): int
    {
        $depth = 0;
        for ($i = $start; $i < $limit; ++$i) {
            $id = $this->tokens[$i]->id;
            if ($id === T_IF || $id === T_FOR || $id === T_FOREACH || $id === T_WHILE || $id === T_SWITCH) {
                $k = ($i + 1 < $limit && $this->tokens[$i + 1]->text === '(') ? $this->closeOf($i + 1) + 1 : $i + 1;
                if ($k < $limit && $this->tokens[$k]->text === ':') {
                    ++$depth;
                    $i = $k;
                }
                continue;
            }
            if ($depth === 0 && in_array($id, $stopTokens, true)) {
                return $i;
            }
            if ($id === T_ENDIF || $id === T_ENDFOR || $id === T_ENDFOREACH || $id === T_ENDWHILE || $id === T_ENDSWITCH) {
                if ($depth > 0) {
                    --$depth;
                }
            }
        }

        return $limit;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function stripOuterParens(int $start, int $end): array
    {
        while ($start < $end && $this->tokens[$start]->text === '(' && ($this->close[$start] ?? -1) === $end - 1) {
            ++$start;
            --$end;
        }

        return [$start, $end];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function splitTopLevel(int $start, int $end, string $delimiter): array
    {
        $parts = [];
        $partStart = $start;
        for ($i = $start; $i < $end; ++$i) {
            if (isset($this->close[$i])) {
                $i = $this->close[$i];
                continue;
            }
            if ($this->tokens[$i]->text === $delimiter) {
                $parts[] = [$partStart, $i];
                $partStart = $i + 1;
            }
        }
        if ($partStart < $end) {
            $parts[] = [$partStart, $end];
        }

        return $parts;
    }

    private function closeOf(int $openIdx): int
    {
        return $this->close[$openIdx] ?? ($this->count - 1);
    }

    /**
     * @param list<PhpToken> $tokens
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    private static function buildBracketMaps(array $tokens): array
    {
        $close = [];
        $open = [];
        /** @var list<array{0: int, 1: string}> $stack */
        $stack = [];
        foreach ($tokens as $i => $tok) {
            if ($tok->text === '(') {
                $stack[] = [$i, ')'];
            } elseif ($tok->text === '[' || $tok->id === T_ATTRIBUTE) {
                $stack[] = [$i, ']'];
            } elseif (TraitMockTokenScope::isOpenBrace($tok)) {
                $stack[] = [$i, '}'];
            } elseif (($tok->text === ')' || $tok->text === ']' || $tok->text === '}') && $stack !== []) {
                $top = $stack[count($stack) - 1];
                if ($top[1] === $tok->text) {
                    array_pop($stack);
                    $close[$top[0]] = $i;
                    $open[$i] = $top[0];
                }
            }
        }

        return [$close, $open];
    }

    private static function shortName(string $fqn): string
    {
        $parts = explode('\\', $fqn);

        return $parts[count($parts) - 1];
    }
}
