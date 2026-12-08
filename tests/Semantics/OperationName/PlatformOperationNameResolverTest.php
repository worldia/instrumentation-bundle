<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Semantics\OperationName;

use Instrumentation\Semantics\OperationName\PlatformOperationNameResolver;
use Instrumentation\Semantics\OperationName\PlatformOperationNameResolverInterface;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Model;

class PlatformOperationNameResolverTest extends TestCase
{
    public function testItImplementsPlatformOperationNameResolverInterface(): void
    {
        $this->assertTrue(is_a(PlatformOperationNameResolver::class, PlatformOperationNameResolverInterface::class, true));
    }

    public function testItDefaultsWhenNoOperationNameIsGiven(): void
    {
        $resolver = new PlatformOperationNameResolver();

        $this->assertSame('chat', $resolver->getOperationName('gpt-4o', []));
    }

    public function testItUsesTheOperationNameFromOptions(): void
    {
        $resolver = new PlatformOperationNameResolver();

        $this->assertSame('chat', $resolver->getOperationName('gpt-4o', ['extra' => ['operation_name' => 'chat']]));
    }

    public function testItFallsBackWhenOperationNameIsNotANonEmptyString(): void
    {
        $resolver = new PlatformOperationNameResolver();

        $this->assertSame('chat', $resolver->getOperationName('gpt-4o', ['extra' => ['operation_name' => 123]]));
        $this->assertSame('chat', $resolver->getOperationName('gpt-4o', ['extra' => ['operation_name' => '']]));
    }

    public function testItReadsTheOperationFromWhatTheModelDoes(): void
    {
        $resolver = new PlatformOperationNameResolver();

        $this->assertSame('embeddings', $resolver->getOperationName('e', [], new Model('e', [Capability::EMBEDDINGS])));
        $this->assertSame('generate_content', $resolver->getOperationName('i', [], new Model('i', [Capability::OUTPUT_IMAGE])));
        $this->assertSame('chat', $resolver->getOperationName('c', [], new Model('c', [Capability::OUTPUT_TEXT, Capability::OUTPUT_IMAGE])));
        $this->assertSame('chat', $resolver->getOperationName('u', [], new Model('u', Capability::cases())), 'a catalog that knows nothing of the model says it can do everything');
    }
}
