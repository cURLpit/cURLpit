<?php

declare(strict_types=1);

namespace Curlpit\Tests;

use Curlpit\Core\Interpolator;
use Curlpit\Tests\Fixtures\EchoOptionMiddleware;

/**
 * {env:NAME} tokens are resolved while the pipeline is built, in autowired scalar options.
 */
final class EnvTokenTest extends PipelineTestCase
{
    /** @var list<string> */
    private array $touched = [];

    protected function tearDown(): void
    {
        foreach ($this->touched as $name) {
            putenv($name);
            unset($_ENV[$name]);
        }
        $this->touched = [];
    }

    private function env(string $name, string $value): void
    {
        $this->touched[] = $name;
        putenv("$name=$value");
    }

    private function echoOf(string $option): string
    {
        return $this->body([
            self::mw(EchoOptionMiddleware::class, ['value' => $option]),
            self::respondWith('echo'),
        ]);
    }

    public function testSimpleTokenInAnAutowiredOption(): void
    {
        $this->env('CURLPIT_T_DRIVER', 'mysql');
        $this->assertSame('mysql', $this->echoOf('{env:CURLPIT_T_DRIVER}'));
    }

    public function testCompositeTokensInAnAutowiredOption(): void
    {
        $this->env('CURLPIT_T_HOST', 'db.local');
        $this->env('CURLPIT_T_NAME', 'shop');
        $this->assertSame(
            'mysql:host=db.local;dbname=shop',
            $this->echoOf('mysql:host={env:CURLPIT_T_HOST};dbname={env:CURLPIT_T_NAME}'),
        );
    }

    public function testAnUnknownVariableLeavesTheTokenAsIs(): void
    {
        $this->env('CURLPIT_T_HOST', 'db.local');
        $this->assertSame(
            'host=db.local;db={env:CURLPIT_T_SURELY_UNSET}',
            $this->echoOf('host={env:CURLPIT_T_HOST};db={env:CURLPIT_T_SURELY_UNSET}'),
        );
    }

    public function testRequestTimeTokensAreNotTouchedAtBuildTime(): void
    {
        $this->assertSame('{attr:foo}/{context:bar}', $this->echoOf('{attr:foo}/{context:bar}'));
    }

    public function testEnvArrayWinsOverGetenv(): void
    {
        $this->env('CURLPIT_T_BOTH', 'from-getenv');
        $_ENV['CURLPIT_T_BOTH'] = 'from-env-array';
        $this->assertSame('from-env-array', $this->echoOf('{env:CURLPIT_T_BOTH}'));
    }

    public function testInterpolatorEnvLookup(): void
    {
        $this->assertNull(Interpolator::env('CURLPIT_T_SURELY_UNSET'));
        $this->env('CURLPIT_T_X', 'v');
        $this->assertSame('v', Interpolator::env('CURLPIT_T_X'));
    }
}
