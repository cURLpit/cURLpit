<?php

declare(strict_types=1);

namespace Curlpit\Tests;

final class HaltMiddlewareTest extends PipelineTestCase
{
    public function testStaticStatusAndEmptyBody(): void
    {
        $r = $this->execute([self::halt(['status_code' => 204])]);
        $this->assertSame(204, $r->getStatusCode());
        $this->assertSame('', (string) $r->getBody());
    }

    public function testStatusFromAttribute(): void
    {
        $r = $this->execute([self::set('s', 418), self::halt(['status_attr' => 's'])]);
        $this->assertSame(418, $r->getStatusCode());
    }

    public function testBodyFromAttributeWithDefaultContentType(): void
    {
        $r = $this->execute([self::set('v', 42), self::respondWith('v')]);
        $this->assertSame('42', (string) $r->getBody());
        $this->assertStringStartsWith('text/plain', $r->getHeaderLine('Content-Type'));
    }

    public function testArrayBodyIsJsonEncoded(): void
    {
        $this->assertSame('{"a":1}', $this->body([self::set('v', ['a' => 1]), self::respondWith('v')]));
    }

    public function testNothingRunsAfterHalt(): void
    {
        $this->assertSame('1', $this->body([self::set('c', 1), self::respondWith('c'), self::inc('c')]));
    }
}
