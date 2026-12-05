<?php

declare(strict_types=1);

namespace MockeryFixture;

use Closure;
use Mockery;

/**
 * First-class callables of undeclared methods that have a CallableSignatureProvider.
 *
 * Mago 1.63+ (#2915) offers unresolved first-class callables to providers and reports
 * methods that every provider declines.
 */
final class FirstClassCallableProviders
{
    public function resolvedOnMock(): Closure
    {
        $mock = Mockery::mock(Greeter::class);

        return $mock->asUndefined(...);
    }

    public function declinedOnNonMock(ApiClient $client): Closure
    {
        return $client->asUndefined(...);
    }
}
