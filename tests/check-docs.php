<?php

declare(strict_types=1);

use MagoMockery\Tests\DocsCheck;

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/DocsCheck.php';

$result = (new DocsCheck())->checkAll();
if ($result['errors'] !== []) {
    foreach ($result['errors'] as $error) {
        fwrite(STDERR, "FAIL docs  {$error}\n");
    }
    exit(1);
}

fwrite(STDOUT, "ok  docs  {$result['pages']} pages, {$result['diagnostics']} diagnostic code(s) verified\n");
