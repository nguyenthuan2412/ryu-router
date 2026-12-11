<?php

declare(strict_types=1);

namespace Ryu\Route\Tests;

use PHPUnit\Framework\TestCase;
use Ryu\Route\Exception\BadRouteException;
use Ryu\Route\RouteParser;

final class RouteParserTest extends TestCase
{
    public function testParsesStaticRoute(): void
    {
        self::assertSame([['/users']], (new RouteParser())->parse('/users'));
    }

    public function testParsesPlaceholderWithNestedBraces(): void
    {
        $variants = (new RouteParser())->parse('/posts/{year:\d{4}}/{slug}');

        self::assertCount(1, $variants);
        self::assertSame('/posts/', $variants[0][0]);
        self::assertSame(['year', '\d{4}'], $variants[0][1]);
        self::assertSame('/', $variants[0][2]);
        self::assertSame(['slug', '[^/]+'], $variants[0][3]);
    }

    public function testParsesOptionalSegments(): void
    {
        $variants = (new RouteParser())->parse('/archive[/{year:\d{4}}[/{month:\d{2}}]]');

        self::assertCount(3, $variants);
        self::assertSame(['/archive'], $variants[0]);
    }

    public function testExpandsWildcardShorthand(): void
    {
        $variants = (new RouteParser())->parse('/files/{*path}');

        self::assertSame(['path', '.+'], $variants[0][1]);
    }

    public function testNormalizesMissingLeadingSlash(): void
    {
        self::assertSame('/users', RouteParser::normalize('users'));
    }

    public function testNormalizesEmptyPatternToRoot(): void
    {
        self::assertSame('/', RouteParser::normalize(''));
    }

    public function testDetectsSlashSpanningConstraints(): void
    {
        self::assertTrue(RouteParser::spansSlashes('.+'));
        self::assertTrue(RouteParser::spansSlashes('.*'));
        self::assertFalse(RouteParser::spansSlashes('\d+'));
        self::assertFalse(RouteParser::spansSlashes(RouteParser::DEFAULT_REGEX));
    }

    public function testRejectsOptionalSegmentNotAtEnd(): void
    {
        $this->expectException(BadRouteException::class);

        (new RouteParser())->parse('/a[/b]/c');
    }

    public function testRejectsUnbalancedOptionals(): void
    {
        $this->expectException(BadRouteException::class);

        (new RouteParser())->parse('/a[/b');
    }

    public function testRejectsEmptyOptionalPart(): void
    {
        $this->expectException(BadRouteException::class);
        $this->expectExceptionMessage('Empty optional part');

        (new RouteParser())->parse('/a[]');
    }
}
