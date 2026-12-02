<?php

declare(strict_types=1);

namespace MagoMockery\Runtime;

use MagoMockery\Tests\DocsCheck;
use PHPUnit\Framework\TestCase;

use function dirname;
use function implode;

require_once dirname(__DIR__) . '/DocsCheck.php';

final class DocsTest extends TestCase
{
    public function testDiagnosticCodesMatchDocsBidirectionally(): void
    {
        $errors = (new DocsCheck())->checkDiagnostics();
        self::assertSame([], $errors, implode("\n", $errors));
    }

    public function testEveryDocPageIsInNavigation(): void
    {
        $errors = (new DocsCheck())->checkNavigation();
        self::assertSame([], $errors, implode("\n", $errors));
    }

    public function testLlmsTxtSectionsMatchNavigationOrder(): void
    {
        $errors = (new DocsCheck())->checkLlmsTxt();
        self::assertSame([], $errors, implode("\n", $errors));
    }

    public function testNoBrokenInternalMarkdownLinks(): void
    {
        $errors = (new DocsCheck())->checkInternalLinks();
        self::assertSame([], $errors, implode("\n", $errors));
    }
}
