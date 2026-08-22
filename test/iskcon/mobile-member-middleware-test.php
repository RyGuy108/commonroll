#!/usr/bin/env php
<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Slim\Middleware\AuthMiddleware;
use ChurchCRM\Slim\Middleware\CorsMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require dirname(__DIR__, 2) . '/src/vendor/autoload.php';

function mobileMemberMiddlewareAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

SystemURLs::init('', ['http://localhost'], dirname(__DIR__, 2) . '/src');
$requestFactory = new ServerRequestFactory();
$memberRequest = $requestFactory->createServerRequest(
    'GET',
    'http://localhost/plugins/iskcon-temple-operations/api/member/v1/snapshot'
);
$handler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return (new Response(503))->withHeader('Access-Control-Allow-Origin', 'https://portal.roundrockiskcon.com');
    }
};

$authResponse = (new AuthMiddleware())->process($memberRequest, $handler);
mobileMemberMiddlewareAssert(
    $authResponse->getStatusCode() === 503,
    'The independent member bearer route was intercepted by the ChurchCRM session middleware.'
);

$corsResponse = (new CorsMiddleware())->process($memberRequest, $handler);
mobileMemberMiddlewareAssert(
    $corsResponse->getHeaderLine('Access-Control-Allow-Origin') === 'https://portal.roundrockiskcon.com',
    'The member API exact origin was replaced by wildcard CORS.'
);

$noOriginHandler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(403);
    }
};
$blockedOriginResponse = (new CorsMiddleware())->process($memberRequest, $noOriginHandler);
mobileMemberMiddlewareAssert(
    !$blockedOriginResponse->hasHeader('Access-Control-Allow-Origin'),
    'A rejected member API origin received wildcard CORS.'
);

$ordinaryRequest = $requestFactory->createServerRequest('GET', 'http://localhost/api/people');
$ordinaryResponse = (new CorsMiddleware())->process($ordinaryRequest, $noOriginHandler);
mobileMemberMiddlewareAssert(
    $ordinaryResponse->getHeaderLine('Access-Control-Allow-Origin') === '*',
    'The existing ChurchCRM CORS behavior changed outside the member API.'
);

echo "ISKCON mobile member middleware tests passed.\n";
