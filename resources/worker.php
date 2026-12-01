<?php

/**
 * Worker entrypoint for projects. Configure the extension host in mago.toml:
 *
 *     [extension-hosts.mockery]
 *     command = ["php", "-d", "xdebug.mode=off", "-d", "pcov.enabled=0", "vendor/alfredbez/mago-mockery/resources/worker.php"]
 */

declare(strict_types=1);

use AlfredBez\MagoMockery\MockeryExtension;
use Mago\Sdk\Worker;

// stdout is Mago's protocol stream; keep PHP errors and stray bootstrap output on stderr.
ini_set('display_errors', 'stderr');

ob_start(static function (string $output): string {
    if ($output !== '') {
        fwrite(STDERR, $output);
    }

    return '';
}, 1);

try {
    (static function (string $script): void {
        $cwd = getcwd();
        $candidates = [];

        if (isset($GLOBALS['_composer_autoload_path']) && is_string($GLOBALS['_composer_autoload_path'])) {
            $candidates[] = $GLOBALS['_composer_autoload_path'];
        }

        // Package installed as vendor/alfredbez/mago-mockery/resources/worker.php.
        $candidates[] = dirname(__DIR__, 3) . '/autoload.php';
        // Invoked via symlinked path repository under vendor/alfredbez/mago-mockery/resources/worker.php.
        $candidates[] = dirname($script, 4) . '/autoload.php';
        // Invoked via vendor/bin/mago-mockery-worker wrapper.
        $candidates[] = dirname($script, 2) . '/autoload.php';
        // Invoked against a clone while cwd has this package linked as a path repository.
        $candidates[] = ($cwd === false ? '.' : $cwd) . '/vendor/autoload.php';
        // Running directly from a checkout of this repository.
        $candidates[] = dirname(__DIR__) . '/vendor/autoload.php';

        $own = realpath(dirname(__DIR__) . '/src');
        $supplies = static function (string $autoloader) use ($own): bool {
            if ($own === false) {
                return false;
            }

            $psr4 = dirname($autoloader) . '/composer/autoload_psr4.php';
            /** @var array<string, list<string>> $map */
            $map = is_file($psr4) ? (require $psr4) : [];

            return in_array($own, array_map(realpath(...), $map['AlfredBez\\MagoMockery\\'] ?? []), true);
        };

        $seen = [];
        foreach ($candidates as $autoloader) {
            if (isset($seen[$autoloader])) {
                continue;
            }
            $seen[$autoloader] = true;

            if (!is_file($autoloader) || !$supplies($autoloader)) {
                continue;
            }

            require $autoloader;

            if (!class_exists(Worker::class) || !class_exists(MockeryExtension::class)) {
                continue;
            }

            (new Worker(MockeryExtension::create()))->run();

            return;
        }

        fwrite(STDERR, "mago-mockery: could not locate the Composer autoloader.\n");
        exit(1);
    })($argv[0]);
} catch (Throwable $error) {
    fwrite(STDERR, 'mago-mockery: ' . $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
