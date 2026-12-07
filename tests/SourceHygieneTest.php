<?php

declare(strict_types=1);

namespace Curlpit\Tests;

use PHPUnit\Framework\TestCase;

final class SourceHygieneTest extends TestCase
{
    public function testEverySourceFileStartsWithAnOpeningPhpTag(): void
    {
        $bad = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../src')) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                if (!str_starts_with((string) file_get_contents($file->getPathname()), '<?php')) {
                    $bad[] = $file->getFilename();
                }
            }
        }

        $this->assertSame([], $bad, 'files without opening <?php tag (would be echoed as plain text)');
    }

    public function testIncrementAndDecrementMiddlewareAreUsable(): void
    {
        $this->assertTrue(class_exists(\Curlpit\Core\Middleware\IncrementMiddleware::class));
        $this->assertTrue(class_exists(\Curlpit\Core\Middleware\DecrementMiddleware::class));
    }
}
