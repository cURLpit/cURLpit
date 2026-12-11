<?php

// Run by AbortMiddlewareTest in a separate PHP process:  php abort_script.php abort|halt

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Curlpit\App\Application;
use Curlpit\Core\ConfigLoader;
use Curlpit\Core\Emitter;
use Curlpit\Tests\Fixtures\EchoOnReturnMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;

$ns   = 'Curlpit\\Core\\Middleware\\';
$last = ($argv[1] ?? 'abort') === 'halt' ? 'HaltMiddleware' : 'AbortMiddleware';

$f   = new Psr17Factory();
$app = (new Application($f, $f))->withConfig(ConfigLoader::fromArray([
    [EchoOnReturnMiddleware::class => []],
    [$ns . 'SetVariableMiddleware' => ['name' => 'msg', 'value' => 'denied']],
    [$ns . $last => ['status_code' => 403, 'body_attr' => 'msg']],
    [$ns . 'SetVariableMiddleware' => ['name' => 'after', 'value' => 'must-not-run']],
]));

$response = $app->handle(new ServerRequest('GET', '/'));
(new Emitter())->emit($response);
echo '|script-continued';
