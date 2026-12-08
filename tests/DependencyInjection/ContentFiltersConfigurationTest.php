<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\DependencyInjection;

use Instrumentation\DependencyInjection\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class ContentFiltersConfigurationTest extends TestCase
{
    /** @return array<string, mixed> */
    private function content(array $content): array
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['tracing' => ['ai' => ['content' => $content]]]]);

        return $config['tracing']['ai']['content'];
    }

    public function testEveryKindHasAWhitelistAndABlacklistEmptyByDefault(): void
    {
        $content = $this->content([]);

        foreach (['request', 'command', 'message'] as $kind) {
            $this->assertSame(['whitelist' => [], 'blacklist' => []], $content[$kind], $kind);
        }
    }

    public function testThePatternsOfEachKindAreKept(): void
    {
        $content = $this->content([
            'request' => ['blacklist' => ['^/api/payments']],
            'command' => ['whitelist' => ['^app:reference:']],
            'message' => ['whitelist' => ['^Platform\\\\ReferenceData\\\\']],
        ]);

        $this->assertSame(['^/api/payments'], $content['request']['blacklist']);
        $this->assertSame(['^app:reference:'], $content['command']['whitelist']);
        $this->assertSame(['^Platform\\\\ReferenceData\\\\'], $content['message']['whitelist']);
    }

    /** @return iterable<string, array{string}> */
    public static function patternsThatDoNotCompile(): iterable
    {
        yield 'a | inside, the delimiter' => ['^/api/(payments|billing)'];
        yield 'an unbalanced parenthesis' => ['^/api/(payments'];
        yield 'a dangling backslash' => ['^Platform\\'];
    }

    #[DataProvider('patternsThatDoNotCompile')]
    public function testABlacklistThatWouldMatchNothingIsRefusedNotIgnored(string $pattern): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('is not a pattern');

        $this->content(['request' => ['blacklist' => [$pattern]]]);
    }

    #[DataProvider('patternsThatDoNotCompile')]
    public function testSoIsAWhitelist(string $pattern): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->content(['message' => ['whitelist' => [$pattern]]]);
    }
}
