<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Semantics\GenAi;

use Instrumentation\Semantics\GenAi\ProviderName;
use PHPUnit\Framework\TestCase;

final class ProviderNameTest extends TestCase
{
    public function testItIsTheBridgeTheModelClassLivesIn(): void
    {
        $this->assertSame('anthropic', ProviderName::of($this->modelOf('Symfony\AI\Platform\Bridge\Anthropic', 'Claude')));
        $this->assertSame('gcp.gemini', ProviderName::of($this->modelOf('Symfony\AI\Platform\Bridge\Gemini', 'Gemini')));
        $this->assertSame('gcp.vertex_ai', ProviderName::of($this->modelOf('Symfony\AI\Platform\Bridge\VertexAi', 'Gemini')));
        $this->assertSame('open_router', ProviderName::of($this->modelOf('Symfony\AI\Platform\Bridge\OpenRouter', 'Model')), 'no well-known name: the bridge in snake case');
    }

    public function testItIsUnknownForAModelOutsideAnyBridge(): void
    {
        $this->assertNull(ProviderName::of(new \Symfony\AI\Platform\Model('m')));
        $this->assertNull(ProviderName::of(null));
    }

    private function modelOf(string $namespace, string $class): object
    {
        $fqcn = $namespace.'\\'.$class;
        if (!class_exists($fqcn)) {
            eval(\sprintf('namespace %s; class %s extends \Symfony\AI\Platform\Model {}', $namespace, $class));
        }

        return new $fqcn('m');
    }
}
