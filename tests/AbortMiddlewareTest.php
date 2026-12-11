<?php

declare(strict_types=1);

namespace Curlpit\Tests;

use Curlpit\Tests\Fixtures\CapturingAbortMiddleware;

final class AbortMiddlewareTest extends PipelineTestCase
{
    protected function setUp(): void
    {
        CapturingAbortMiddleware::reset();
    }

    /** @return array{0:\Psr\Http\Message\ResponseInterface,1:array} the emitted response, and the pipeline result */
    private function abort(array $options, array $attributes = []): array
    {
        $result = $this->execute([self::mw(CapturingAbortMiddleware::class, $options)], $attributes);

        $this->assertSame(1, CapturingAbortMiddleware::$terminated, 'terminate() must be called exactly once');
        $this->assertCount(1, CapturingAbortMiddleware::$emitted);

        return [CapturingAbortMiddleware::$emitted[0], [$result]];
    }

    public function testDefaultStatusIs500WithAnEmptyBody(): void
    {
        [$r] = $this->abort([]);
        $this->assertSame(500, $r->getStatusCode());
        $this->assertSame('', (string) $r->getBody());
    }

    public function testStaticStatusAndBodyFromAnAttribute(): void
    {
        [$r] = $this->abort(['status_code' => 403, 'body_attr' => 'm'], ['m' => 'denied']);
        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame('denied', (string) $r->getBody());
        $this->assertStringStartsWith('text/plain', $r->getHeaderLine('Content-Type'));
    }

    public function testStatusFromAnAttribute(): void
    {
        [$r] = $this->abort(['status_attr' => 's'], ['s' => 418]);
        $this->assertSame(418, $r->getStatusCode());
    }

    public function testAnInvalidStatusFromAnAttributeFallsBackTo500(): void
    {
        foreach ([0, 99, 600, 'nonsense'] as $bad) {
            CapturingAbortMiddleware::reset();
            [$r] = $this->abort(['status_attr' => 's', 'status_code' => 503], ['s' => $bad]);
            $this->assertSame(500, $r->getStatusCode(), var_export($bad, true));
        }
    }

    public function testArraysAreSentAsJsonWithTheGivenContentType(): void
    {
        [$r] = $this->abort(['body_attr' => 'm', 'content_type' => 'application/json'], ['m' => ['error' => 'nope']]);
        $this->assertSame('{"error":"nope"}', (string) $r->getBody());
        $this->assertSame('application/json', $r->getHeaderLine('Content-Type'));
    }

    public function testInvalidUtf8DoesNotBreakTheAbort(): void
    {
        [$r] = $this->abort(['body_attr' => 'm'], ['m' => ['bad' => "\xB1\x31"]]);
        $this->assertSame(500, $r->getStatusCode());
        $this->assertNotSame('', (string) $r->getBody());
    }

    // ---- the real thing: exit() skips the way back through the pipeline -------------------

    /** @return array{0:string,1:string,2:int} stdout, stderr, exit code */
    private function runScript(string $mode): array
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is disabled');
        }

        $p = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/abort_script.php', $mode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [(string) $out, (string) $err, proc_close($p)];
    }

    public function testAbortSendsTheResponseAndNothingRunsAfterIt(): void
    {
        [$out, $err, $code] = $this->runScript('abort');

        $this->assertSame('denied', $out, 'body sent, and the script did not continue');
        $this->assertSame('', $err, 'the middleware before Abort never saw the response come back');
        $this->assertSame(0, $code);
    }

    public function testHaltForContrastReturnsTheResponseThroughThePipeline(): void
    {
        [$out, $err] = $this->runScript('halt');

        $this->assertSame('denied|script-continued', $out);
        $this->assertSame('[back]', $err, 'the response travelled back through the earlier middleware');
    }
}
