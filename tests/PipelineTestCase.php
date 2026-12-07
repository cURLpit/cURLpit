<?php

declare(strict_types=1);

namespace Curlpit\Tests;

use Curlpit\App\Application;
use Curlpit\Core\ConfigLoader;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Base class: runs a middleware.json-style definition through the real
 * Application and offers short builders for the entries used in the tests.
 */
abstract class PipelineTestCase extends TestCase
{
    protected const NS = 'Curlpit\\Core\\Middleware\\';

    /** @param list<array<string,mixed>> $middleware */
    protected function execute(array $middleware, array $attributes = []): ResponseInterface
    {
        $factory = new Psr17Factory();
        $app     = (new Application($factory, $factory))
            ->withConfig(ConfigLoader::fromArray($middleware));

        $request = new ServerRequest('GET', '/');
        foreach ($attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return $app->handle($request);
    }

    /** Same as execute(), but from a full config incl. "use" aliases (goes through ConfigLoader::fromJson). */
    protected function runConfig(array $config): ResponseInterface
    {
        $factory = new Psr17Factory();
        $app     = (new Application($factory, $factory))
            ->withConfig(ConfigLoader::fromJson(json_encode($config, JSON_THROW_ON_ERROR)));

        return $app->handle(new ServerRequest('GET', '/'));
    }

    /** Runs the pipeline and returns the body of the (final) response as string. */
    protected function body(array $middleware, array $attributes = []): string
    {
        return (string) $this->execute($middleware, $attributes)->getBody();
    }

    // ---- entry builders ----------------------------------------------------

    protected static function mw(string $class, array $options = []): array
    {
        $class = str_contains($class, '\\') ? $class : self::NS . $class . 'Middleware';
        return [$class => $options];
    }

    protected static function set(string $name, mixed $value): array
    {
        return self::mw('SetVariable', ['name' => $name, 'value' => $value]);
    }

    protected static function inc(string $name, ?string $label = null): array
    {
        $e = self::mw('Increment', ['name' => $name]);
        return $label === null ? $e : [array_key_first($e) => ['name' => $name, 'label' => $label]];
    }

    /** @param array<string,mixed> $cond */
    protected static function whenAttr(string $attr, string $op, mixed $value): array
    {
        return ['type' => 'attr', 'name' => $attr, $op => $value];
    }

    protected static function if(array $condition, array $then, array $else = []): array
    {
        $o = ['condition' => $condition, 'then' => $then];
        if ($else !== []) {
            $o['else'] = $else;
        }
        return self::mw('If', $o);
    }




    protected static function halt(array $options = []): array
    {
        return self::mw('Halt', $options);
    }

    /** Terminal: respond with the given attribute as body (200). */
    protected static function respondWith(string $attr): array
    {
        return self::halt(['body_attr' => $attr]);
    }
}
