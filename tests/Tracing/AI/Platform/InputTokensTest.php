<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Tracing\AI\Platform;

use Instrumentation\Tracing\AI\Platform\InputTokens;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

final class InputTokensTest extends TestCase
{
    public function testAProviderThatReportsItsCacheApartHasItAdded(): void
    {
        $this->assertSame(1330, InputTokens::of(new TokenUsage(promptTokens: 30, cacheCreationTokens: 300, cacheReadTokens: 1000)));
        $this->assertSame(530, InputTokens::of(new TokenUsage(promptTokens: 30, cacheCreationTokens: 500)));
    }

    public function testAProviderThatCountsItsCachedTokensInThePromptIsLeftAsItIs(): void
    {
        $this->assertSame(1200, InputTokens::of(new TokenUsage(promptTokens: 1200, cachedTokens: 900)));
        $this->assertSame(10, InputTokens::of(new TokenUsage(promptTokens: 10)));
        $this->assertNull(InputTokens::of(new TokenUsage()));
    }
}
