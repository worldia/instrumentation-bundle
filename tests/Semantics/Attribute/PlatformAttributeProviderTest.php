<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Semantics\Attribute;

use Instrumentation\Semantics\Attribute\PlatformAttributeProvider;
use Instrumentation\Semantics\Attribute\PlatformAttributeProviderInterface;
use PHPUnit\Framework\TestCase;

class PlatformAttributeProviderTest extends TestCase
{
    public function testItImplementsPlatformAttributeProviderInterface(): void
    {
        $this->assertTrue(is_a(PlatformAttributeProvider::class, PlatformAttributeProviderInterface::class, true));
    }

    public function testItSetsGenAiAttributes(): void
    {
        $provider = new PlatformAttributeProvider();
        $attributes = $provider->getAttributes('app.ai.platform', 'gpt-4o', 'chat', 'openai');

        $this->assertSame('chat', $attributes['gen_ai.operation.name']);
        $this->assertSame('openai', $attributes['gen_ai.provider.name']);
        $this->assertSame('gpt-4o', $attributes['gen_ai.request.model']);
        $this->assertSame('app.ai.platform', $attributes['ai.platform.name']);
        $this->assertArrayNotHasKey('gen_ai.system', $attributes, 'deprecated for gen_ai.provider.name');
    }

    public function testItSetsTheRequestParametersWhateverTheBridgeCallsThem(): void
    {
        $attributes = (new PlatformAttributeProvider())->getAttributes('p', 'm', 'chat', null, [
            'temperature' => 0.2,
            'max_output_tokens' => 800,
            'top_p' => '0.9',
            'stop' => 'END',
            'extra' => ['seed' => 7],
        ]);

        $this->assertSame(0.2, $attributes['gen_ai.request.temperature']);
        $this->assertSame(800, $attributes['gen_ai.request.max_tokens']);
        $this->assertArrayNotHasKey('gen_ai.request.top_p', $attributes, 'a parameter that is not a number is not one');
        $this->assertSame(['END'], $attributes['gen_ai.request.stop_sequences']);
        $this->assertSame(7, $attributes['gen_ai.request.seed']);
        $this->assertArrayNotHasKey('gen_ai.provider.name', $attributes);
    }
}
