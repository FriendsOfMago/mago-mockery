<?php

declare(strict_types=1);

namespace MagoMockery\Tests;

use FilesystemIterator;
use Mago\Sdk\Analyzer\PluginRegistry;
use MagoMockery\MockeryExtension;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

final class DocsCheck
{
    private readonly string $root;
    private readonly string $docsDir;
    private readonly string $zensicalPath;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? dirname(__DIR__);
        $this->docsDir = $this->root . '/docs';
        $this->zensicalPath = $this->root . '/zensical.toml';
    }

    /**
     * @return array{errors: list<string>, pages: int, diagnostics: int}
     */
    public function checkAll(): array
    {
        $discovery = $this->discoverDiagnosticCodes();
        $errors = array_merge(
            $this->checkDiagnostics($discovery),
            $this->checkNavigation(),
            $this->checkLlmsTxt(),
            $this->checkInternalLinks(),
        );

        return [
            'errors' => $errors,
            'pages' => count($this->diskPages()),
            'diagnostics' => count($discovery['codes']),
        ];
    }

    /**
     * @param array{codes: list<string>, pluginIds: list<string>, errors: list<string>}|null $discovery
     * @return list<string>
     */
    public function checkDiagnostics(?array $discovery = null): array
    {
        $discovery ??= $this->discoverDiagnosticCodes();
        $errors = $discovery['errors'];
        $codes = $discovery['codes'];
        $pluginIds = $discovery['pluginIds'];

        if ($codes === []) {
            $errors[] = 'No diagnostic codes discovered in src/.';
        }

        $diagnosticsPath = $this->docsDir . '/analyzer/diagnostics.md';
        if (!is_file($diagnosticsPath)) {
            return [...$errors, 'Missing docs/analyzer/diagnostics.md.'];
        }

        $diagnosticsDoc = (string) file_get_contents($diagnosticsPath);
        if (trim($diagnosticsDoc) === '') {
            return [...$errors, 'docs/analyzer/diagnostics.md is empty.'];
        }

        $headings = [];
        foreach (self::nonFencedLines($diagnosticsDoc) as $line) {
            if (preg_match('/^#{2,6}\s+(.+?)\s*#*$/', $line, $m) === 1) {
                $headings[trim(str_replace('`', '', $m[1]))] = true;
            }
        }
        foreach ($codes as $code) {
            if (!isset($headings[$code])) {
                $errors[] = "Diagnostic code `{$code}` is missing a heading in docs/analyzer/diagnostics.md.";
            }
        }

        if ($pluginIds !== []) {
            $codeSet = array_fill_keys($codes, true);
            $pluginPattern = implode('|', array_map(static fn (string $id): string => preg_quote($id, '/'), $pluginIds));
            $pattern = '/(?<![A-Za-z0-9\/-])(?:' . $pluginPattern . ')\/[a-z0-9]+(?:-[a-z0-9]+)*(?![A-Za-z0-9\/-])/';
            if (preg_match_all($pattern, $diagnosticsDoc, $matches) > 0) {
                foreach (array_unique($matches[0]) as $documentedCode) {
                    if (!isset($codeSet[$documentedCode])) {
                        $errors[] = "Stale diagnostic code `{$documentedCode}` in docs/analyzer/diagnostics.md is not defined in src/.";
                    }
                }
            }
        }

        return $errors;
    }

    /** @return list<string> */
    public function checkNavigation(): array
    {
        $diskPages = $this->diskPages();
        $navPages = $this->tomlPages('/^nav\s*=\s*\[\n.*?^\]\s*$/ms');
        if ($navPages === []) {
            return ['Could not parse nav pages from zensical.toml.'];
        }

        $errors = [];
        if (count(array_unique($navPages)) !== count($navPages)) {
            $errors[] = 'zensical.toml nav contains duplicate page entries.';
        }
        if (($missing = array_values(array_diff($diskPages, $navPages))) !== []) {
            $errors[] = 'Docs files missing from zensical.toml nav: ' . implode(', ', $missing);
        }
        if (($extra = array_values(array_diff($navPages, $diskPages))) !== []) {
            $errors[] = 'zensical.toml nav references missing files: ' . implode(', ', $extra);
        }

        return $errors;
    }

    /** @return list<string> */
    public function checkLlmsTxt(): array
    {
        $navPages = $this->tomlPages('/^nav\s*=\s*\[\n.*?^\]\s*$/ms');
        $llmsPages = $this->tomlPages('/^\[project\.plugins\.llmstxt\.sections\]\n.*?(?=^\[|\z)/ms');
        if ($llmsPages === []) {
            return ['Could not parse [project.plugins.llmstxt.sections] from zensical.toml.'];
        }

        return $navPages === $llmsPages
            ? []
            : ['zensical.toml [project.plugins.llmstxt.sections] must list the exact same pages as nav in the exact same order.'];
    }

    /** @return list<string> */
    public function checkInternalLinks(): array
    {
        $docsReal = realpath($this->docsDir);
        if ($docsReal === false) {
            return ['Docs directory does not exist.'];
        }
        $docsRealPrefix = rtrim($docsReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        $contentsByPage = [];
        $anchorsByPage = [];
        foreach ($this->diskPages() as $page) {
            $raw = (string) file_get_contents($this->docsDir . '/' . $page);
            $contentsByPage[$page] = $raw;
            $anchorsByPage[$page] = self::extractHeadingAnchors($raw);
        }

        $errors = [];
        foreach ($contentsByPage as $page => $raw) {
            $pageDir = dirname($page);
            foreach (self::nonFencedLines($raw) as $line) {
                $stripped = (string) preg_replace('/(`+)(?!`)(.*?)(?<!`)\1/', 'CODE', $line);
                if (preg_match_all('/(?<!!)\[[^\]]+\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $stripped, $matches) === 0) {
                    continue;
                }
                foreach ($matches[1] as $target) {
                    if (preg_match('/^(?:https?:\/\/|mailto:)/', $target) === 1) {
                        continue;
                    }
                    [$pathPart, $anchorPart] = array_pad(explode('#', $target, 2), 2, null);
                    $resolvedPage = $pathPart === '' ? $page : self::normalizeRelativePath($pageDir, $pathPart);
                    $resolvedPath = ($resolvedPage !== null && $resolvedPage !== '') ? $this->docsDir . '/' . $resolvedPage : null;
                    $resolvedReal = $resolvedPath !== null ? realpath($resolvedPath) : false;

                    if ($resolvedPath === null || !is_file($resolvedPath) || $resolvedReal === false || !str_starts_with($resolvedReal, $docsRealPrefix)) {
                        $errors[] = "Broken internal link in docs/{$page}: `{$target}`.";
                        continue;
                    }
                    if ($anchorPart !== null && $anchorPart !== '' && !isset($anchorsByPage[$resolvedPage][$anchorPart])) {
                        $errors[] = "Broken internal anchor in docs/{$page}: `{$target}` (missing `#{$anchorPart}` in docs/{$resolvedPage}).";
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @return array{codes: list<string>, pluginIds: list<string>, errors: list<string>}
     */
    public function discoverDiagnosticCodes(): array
    {
        $pluginIds = [];
        $ownersByFile = [];
        $codes = [];
        $errors = [];

        foreach (MockeryExtension::plugins(strictMockedMethods: true, namedFetch: true) as $plugin) {
            $pluginId = $plugin->getDefinition()->identifier;
            $pluginIds[] = $pluginId;

            $registry = new PluginRegistry();
            $plugin->register($registry);

            $ownedObjects = [$plugin];
            foreach (get_class_methods($registry) as $method) {
                if (!str_starts_with($method, 'get')) {
                    continue;
                }
                $items = $registry->{$method}();
                if (is_array($items)) {
                    foreach ($items as $item) {
                        if (is_object($item)) {
                            $ownedObjects[] = $item;
                        }
                    }
                }
            }

            foreach ($ownedObjects as $object) {
                $ref = new ReflectionClass($object);
                $file = $ref->getFileName();
                if (is_string($file)) {
                    $ownersByFile[realpath($file) ?: $file][$pluginId] = true;
                }
                if ($ref->hasConstant('ISSUE_CODE') && is_string($val = $ref->getConstant('ISSUE_CODE')) && $val !== '') {
                    $codes[str_contains($val, '/') ? $val : $pluginId . '/' . $val] = true;
                }
            }
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root . '/src', FilesystemIterator::SKIP_DOTS),
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $realFile = realpath($file->getPathname()) ?: $file->getPathname();
            $relativeFile = str_replace('\\', '/', substr($file->getPathname(), strlen($this->root) + 1));
            $source = self::stripPhpComments((string) file_get_contents($realFile));

            $localConstants = [];
            if (preg_match_all('/\bconst\s+([A-Z][A-Z0-9_]*)\s*=\s*[\'"]([a-z0-9\/-]+)[\'"]/', $source, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $match) {
                    $localConstants[$match[1]] = $match[2];
                }
            }

            $rawCodes = isset($localConstants['ISSUE_CODE']) ? [$localConstants['ISSUE_CODE']] : [];
            if (preg_match_all('/->report\s*\(\s*Level::[A-Za-z]+\s*,\s*[\'"]([a-z0-9\/-]+)[\'"]/', $source, $m) > 0) {
                $rawCodes = array_merge($rawCodes, $m[1]);
            }
            if (preg_match_all('/->report\s*\(\s*Level::[A-Za-z]+\s*,\s*([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Z][A-Z0-9_]*)\b/', $source, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as [, $cls, $const]) {
                    if (($cls === 'self' || $cls === 'static') && isset($localConstants[$const])) {
                        $rawCodes[] = $localConstants[$const];
                    } elseif ($cls !== 'self' && $cls !== 'static' && defined($cls . '::' . $const) && is_string($val = constant($cls . '::' . $const))) {
                        $rawCodes[] = $val;
                    } else {
                        $errors[] = "Could not resolve {$cls}::{$const} in {$relativeFile}.";
                    }
                }
            }

            foreach (array_unique($rawCodes) as $rawCode) {
                if (str_contains($rawCode, '/')) {
                    $codes[$rawCode] = true;
                    continue;
                }
                $owners = array_keys($ownersByFile[$realFile] ?? []);
                if ($owners === []) {
                    $errors[] = "Diagnostic code `{$rawCode}` in {$relativeFile} is not owned by any registered plugin.";
                    continue;
                }
                foreach ($owners as $ownerId) {
                    $codes[$ownerId . '/' . $rawCode] = true;
                }
            }
        }

        $codeList = array_keys($codes);
        sort($codeList);
        $pluginIds = array_values(array_unique($pluginIds));
        sort($pluginIds);

        return ['codes' => $codeList, 'pluginIds' => $pluginIds, 'errors' => $errors];
    }

    /** @return list<string> */
    public function diskPages(): array
    {
        $pages = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->docsDir, FilesystemIterator::SKIP_DOTS),
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'md') {
                $pages[] = str_replace('\\', '/', substr($file->getPathname(), strlen($this->docsDir) + 1));
            }
        }
        sort($pages);

        return $pages;
    }

    public static function slugify(string $heading): string
    {
        $text = strip_tags($heading);
        $text = (string) preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text);
        $text = str_replace(['`', '*'], '', $text);
        $text = (string) preg_replace('/(?<!\w)_+([^_]+)_+(?!\w)/', '$1', $text);
        $text = (string) preg_replace('/[^\w\s-]/u', '', $text);
        $text = strtolower(trim($text));

        return trim((string) preg_replace('/[-\s]+/', '-', $text), '-');
    }

    /** @return list<string> */
    private function tomlPages(string $pattern): array
    {
        $raw = is_file($this->zensicalPath) ? file_get_contents($this->zensicalPath) : false;
        if ($raw === false) {
            return [];
        }
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);
        $clean = (string) preg_replace('/(?:"(?:\\\\.|[^"\\\\])*"|\'[^\']*\')(*SKIP)(*F)|#.*/', '', $normalized);
        if (preg_match($pattern, $clean, $block) !== 1) {
            return [];
        }
        preg_match_all('/"([A-Za-z0-9_\/-]+\.md)"/', $block[0], $matches);

        return array_values($matches[1]);
    }

    /** @return list<string> */
    private static function nonFencedLines(string $markdown): array
    {
        $inFence = false;
        $fenceChar = '';
        $fenceLen = 0;
        $lines = [];

        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (!$inFence) {
                if (preg_match('/^[ \t]*(`{3,}|~{3,})(.*)$/', $line, $m) === 1 && ($m[1][0] !== '`' || !str_contains($m[2], '`'))) {
                    $inFence = true;
                    $fenceChar = $m[1][0];
                    $fenceLen = strlen($m[1]);
                    continue;
                }
                $lines[] = $line;
                continue;
            }
            if (preg_match('/^[ \t]*' . preg_quote($fenceChar, '/') . '{' . $fenceLen . ',}[ \t]*$/', $line) === 1) {
                $inFence = false;
            }
        }

        return $lines;
    }

    /** @return array<string, true> */
    private static function extractHeadingAnchors(string $markdown): array
    {
        $counts = [];
        $anchors = [];
        foreach (self::nonFencedLines($markdown) as $line) {
            if (preg_match('/^#{1,6}\s+(.+?)\s*#*$/', $line, $m) !== 1) {
                continue;
            }
            $base = self::slugify($m[1]);
            if ($base === '') {
                continue;
            }
            if (isset($counts[$base])) {
                $counts[$base]++;
                $anchors[$base . '_' . $counts[$base]] = true;
                $anchors[$base . '-' . $counts[$base]] = true;
            } else {
                $counts[$base] = 0;
                $anchors[$base] = true;
            }
        }

        return $anchors;
    }

    private static function stripPhpComments(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                $out .= $token;
            } elseif ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                $out .= $token[1];
            }
        }

        return $out;
    }

    private static function normalizeRelativePath(string $baseDir, string $target): ?string
    {
        $combined = ($baseDir === '' || $baseDir === '.') ? $target : $baseDir . '/' . $target;
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $combined)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        return implode('/', $parts);
    }
}
