<?php

declare(strict_types=1);

namespace AlfredBez\MagoMockery;

use AlfredBez\MagoMockery\Analyzer\MockeryPlugin;
use AlfredBez\MagoMockery\Analyzer\NamedFetchMockPlugin;
use Composer\InstalledVersions;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Extension;

use function class_exists;

final class MockeryExtension
{
    public const VERSION = '1.0.2';

    private const PACKAGE = 'alfredbez/mago-mockery';

    private function __construct() {}

    public static function create(): Extension
    {
        return new Extension(
            identifier: self::PACKAGE,
            name: 'Mockery',
            version: self::resolveVersion(),
            analyzerPlugins: self::plugins(),
        );
    }

    /**
     * Returns the analyzer plugins for composition inside another extension host.
     *
     * @return list<Plugin>
     */
    public static function plugins(?bool $strictMockedMethods = null, bool $namedFetch = true): array
    {
        $plugins = [new MockeryPlugin($strictMockedMethods)];
        if ($namedFetch) {
            $plugins[] = new NamedFetchMockPlugin();
        }

        return $plugins;
    }

    private static function resolveVersion(): string
    {
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::PACKAGE)) {
            $pretty = InstalledVersions::getPrettyVersion(self::PACKAGE);
            if ($pretty !== null && $pretty !== '' && $pretty !== '1.0.0+no-version-set') {
                return $pretty;
            }
        }

        return self::VERSION;
    }
}
