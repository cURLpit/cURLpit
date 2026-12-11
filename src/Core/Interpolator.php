<?php

declare(strict_types=1);

namespace Curlpit\Core;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves template tokens in strings.
 *
 * Supported tokens:
 * - {attr:key}             → ServerRequestInterface::getAttribute('key')
 * - {attr:key.nested.path} → dot-notation into array attributes
 * - {context:key}          → LoopContext::get('key')
 * - {env:VAR_NAME}         → getenv('VAR_NAME') / $_ENV['VAR_NAME']
 *
 * If a token is the entire value (not embedded in a larger string),
 * the raw type is preserved (array, int, bool, etc.).
 * If embedded in a larger string, all tokens are cast to string.
 *
 * New token types can be added by extending resolveToken().
 */
class Interpolator
{
    private const TOKEN_PATTERN = '/\{(attr|context|env):([^}]+)\}/';

    /**
     * Resolves all tokens in a template value.
     *
     * If $value is not a string, it is returned as-is.
     */
    public function resolve(
        mixed $value,
        ServerRequestInterface $request,
        LoopContext $ctx,
    ): mixed {
        if (!is_string($value)) {
            return $value;
        }

        // Full-value single token – preserve raw type
        if (preg_match('/^' . self::TOKEN_PATTERN . '$/', $value, $matches)) {
            return $this->resolveToken($matches[1], $matches[2], $request, $ctx);
        }

        // Inline token(s) – interpolate as string
        return preg_replace_callback(
            self::TOKEN_PATTERN,
            function (array $m) use ($request, $ctx): string {
                $resolved = $this->resolveToken($m[1], $m[2], $request, $ctx);
                return is_array($resolved)
                    ? json_encode($resolved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : (string) ($resolved ?? '');
            },
            $value,
        ) ?? $value;
    }

    /**
     * Resolves a single token by source and path.
     * Override in subclass to add custom token types.
     */
    protected function resolveToken(
        string $source,
        string $path,
        ServerRequestInterface $request,
        LoopContext $ctx,
    ): mixed {
        return match ($source) {
            'attr'    => $this->getAttribute($path, $request),
            'context' => $ctx->get($path),
            'env'     => $this->getEnv($path),
            default   => null,
        };
    }

    // -------------------------------------------------------------------------

    private function getAttribute(string $path, ServerRequestInterface $request): mixed
    {
        $parts = explode('.', $path, 2);
        $value = $request->getAttribute($parts[0]);

        if (isset($parts[1]) && is_array($value)) {
            return $this->dotGet($value, $parts[1]);
        }

        return $value;
    }

    private function getEnv(string $name): string|null
    {
        return self::env($name);
    }

    /**
     * Looks up an environment variable exactly like an {env:...} token does:
     * $_ENV first, then getenv(). Returns null when the variable is not set.
     */
    public static function env(string $name): ?string
    {
        if (isset($_ENV[$name])) {
            return (string) $_ENV[$name];
        }

        $value = getenv($name);
        return $value !== false ? $value : null;
    }

    private function dotGet(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }
        return $data;
    }
}
