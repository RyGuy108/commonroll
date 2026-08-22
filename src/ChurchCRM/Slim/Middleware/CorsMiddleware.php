<?php
namespace ChurchCRM\Slim\Middleware;

use ChurchCRM\dto\SystemURLs;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;

class CorsMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $memberApiPath = SystemURLs::getRootPath() . '/plugins/iskcon-temple-operations/api/member/v1';
        $requestPath = $request->getUri()->getPath();
        if ($requestPath === $memberApiPath || str_starts_with($requestPath, $memberApiPath . '/')) {
            // The member API applies an exact configured origin allowlist in
            // its own route. Never replace that decision with the legacy
            // wildcard used by ChurchCRM's internal same-origin endpoints.
            return $response;
        }
        return $response
            ->withHeader('Access-Control-Allow-Origin', '*')
            ->withHeader('Access-Control-Allow-Headers', 'X-Requested-With, Content-Type, Accept, Origin, Authorization')
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS')
            ->withHeader('Access-Control-Expose-Headers', 'X-CRM-Version');
    }
}
