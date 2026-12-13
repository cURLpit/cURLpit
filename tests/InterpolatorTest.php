<?php

declare(strict_types=1);

namespace Curlpit\Tests;

use Curlpit\Core\Interpolator;
use Curlpit\Core\LoopContext;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/** How tokens resolve. Every call runs with PHP warnings turned into exceptions, as a debug error handler does. */
final class InterpolatorTest extends TestCase
{
    private function resolve(mixed $value, array $attrs = [], array $ctx = []): mixed
    {
        $request = new ServerRequest('GET', '/');
        foreach ($attrs as $k => $v) {
            $request = $request->withAttribute($k, $v);
        }

        set_error_handler(static function (int $no, string $msg): never {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            return (new Interpolator())->resolve($value, $request, new LoopContext($ctx));
        } finally {
            restore_error_handler();
        }
    }

    public function testTokensResolveWithoutRaisingAnyPhpWarning(): void
    {
        // the whole value is a token: once raised "preg_match(): Unknown modifier '\'"
        $this->assertSame('7', $this->resolve('{attr:id}', ['id' => 7]));
        $this->assertSame('/posts/7/comments', $this->resolve('/posts/{attr:id}/comments', ['id' => 7]));
    }

    public function testASingleTokenIsAStringLikeAnyOtherToken(): void
    {
        $this->assertSame('404', $this->resolve('{attr:status}', ['status' => 404]));
        $this->assertSame('{"id":7,"title":"x"}', $this->resolve('{attr:post}', ['post' => ['id' => 7, 'title' => 'x']]));
    }

    public function testAMissingAttributeIsAnEmptyString(): void
    {
        $this->assertSame('', $this->resolve('{attr:nope}'));
        $this->assertSame('x=', $this->resolve('x={attr:nope}'));
    }

    public function testAnArrayInsideAStringIsJsonEncoded(): void
    {
        $this->assertSame('x={"a":1}', $this->resolve('x={attr:o}', ['o' => ['a' => 1]]));
    }

    public function testDotPathIntoAnArrayAttribute(): void
    {
        $this->assertSame('3', $this->resolve('{attr:post.userId}', ['post' => ['userId' => 3]]));
        $this->assertSame('/u/3', $this->resolve('/u/{attr:post.userId}', ['post' => ['userId' => 3]]));
    }

    public function testContextAndEnvTokens(): void
    {
        $this->assertSame('b', $this->resolve('{context:a}', [], ['a' => 'b']));

        putenv('CURLPIT_TEST_KEY=s3cret');
        try {
            $this->assertSame('s3cret', $this->resolve('{env:CURLPIT_TEST_KEY}'));
        } finally {
            putenv('CURLPIT_TEST_KEY');
        }
    }

    public function testNonStringValuesPassThrough(): void
    {
        $this->assertSame(5, $this->resolve(5));
        $this->assertSame(['a' => 1], $this->resolve(['a' => 1]));
    }
}
