<?php

declare(strict_types=1);

namespace AlfredBez\MagoMockery\Analyzer\Providers;

use Mago\Sdk\Analyzer\CallableSignatureProvider;
use Mago\Sdk\Analyzer\CallableSignatureProviderContext;
use Mago\Sdk\Analyzer\EffectiveCallableSignature;
use Mago\Sdk\Analyzer\MethodReturnTypeProvider;
use Mago\Sdk\Analyzer\MethodTarget;
use Mago\Sdk\Analyzer\ReturnTypeProviderContext;
use Mago\Sdk\Analyzer\Type;
use Mago\Sdk\Analyzer\Type\NamedObjectType;
use Mago\Sdk\Analyzer\UndeclaredReturnTypeProvider;

use function strtolower;

/**
 * Resolves `asUndefined()` on `T&MockInterface` intersections.
 *
 * `asUndefined()` is declared on `Mockery\Mock` rather than `Mockery\MockInterface`,
 * so Mago looks it up on `T`. Isolating `MethodTarget::anyClass('asUndefined')` in its
 * own undeclared-only provider keeps `ExpectationAndMatcherSignatureProvider` out of
 * the Rust wildcard indices and avoids overriding declared `asUndefined()` methods.
 *
 * @internal
 */
final class AsUndefinedMethodProvider implements
    MethodReturnTypeProvider,
    UndeclaredReturnTypeProvider,
    CallableSignatureProvider
{
    public function getTargets(): array
    {
        return [
            MethodTarget::anyClass('asUndefined'),
        ];
    }

    public function getCallableSignature(CallableSignatureProviderContext $context): ?EffectiveCallableSignature
    {
        if (strtolower($context->invocation->name) !== 'asundefined') {
            return null;
        }

        if (!self::isMockReceiver($context->invocation->receiverType)) {
            return null;
        }

        return new EffectiveCallableSignature(
            parameters: [],
            allowsNamedArguments: true,
            displayName: 'Mockery\\Mock::asUndefined',
        );
    }

    public function getReturnType(ReturnTypeProviderContext $context): ?Type
    {
        if (strtolower($context->invocation->name) !== 'asundefined') {
            return null;
        }

        if (!self::isMockReceiver($context->invocation->receiverType)) {
            return null;
        }

        return $context->invocation->receiverType;
    }

    private static function isMockReceiver(?Type $receiverType): bool
    {
        if ($receiverType === null) {
            return false;
        }

        foreach ($receiverType->atomicTypes as $atomic) {
            if (self::namedObjectIsMockeryMock($atomic)) {
                continue;
            }

            $hasMockIntersection = false;
            if ($atomic instanceof NamedObjectType) {
                foreach ($atomic->intersections ?? [] as $intersection) {
                    if (self::namedObjectIsMockeryMock($intersection)) {
                        $hasMockIntersection = true;
                        break;
                    }
                }
            }

            if (!$hasMockIntersection) {
                return false;
            }
        }

        return true;
    }

    private static function namedObjectIsMockeryMock(object $atomic): bool
    {
        if (!$atomic instanceof NamedObjectType) {
            return false;
        }

        $lower = strtolower($atomic->name);

        return $lower === 'mockery\\mock'
            || $lower === 'mockery\\mockinterface'
            || $lower === 'mockery\\legacymockinterface';
    }
}
