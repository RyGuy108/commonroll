<?php

declare(strict_types=1);

use ChurchCRM\Plugins\IskconIntakeReview\IskconIntakeReviewPlugin;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

$plugin = IskconIntakeReviewPlugin::getInstance();
if ($plugin === null) {
    return;
}

$app->get('/iskcon-intake-review/launch', function (Request $request, Response $response) use ($plugin): Response {
    if (!$plugin->canCurrentUserReview()) {
        $response->getBody()->write('<!doctype html><title>Access denied</title><h1>Access denied</h1><p>Your ChurchCRM account has not been nominated to review website signups.</p>');
        return $response
            ->withStatus(403)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    $endpoint = $plugin->getReviewEndpoint();
    $assertion = $plugin->createReviewAssertion();
    $nonce = base64_encode(random_bytes(18));
    $escape = static fn (string $value): string => htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Opening website signups</title></head><body>'
        . '<main><h1>Opening website signups</h1><p>Your nominated staff access is being verified.</p>'
        . '<form id="review-launch" method="post" action="' . $escape($endpoint) . '">'
        . '<input type="hidden" name="assertion" value="' . $escape($assertion) . '">'
        . '<button type="submit">Continue</button></form></main>'
        . '<script nonce="' . $escape($nonce) . '">document.getElementById("review-launch").submit();</script>'
        . '</body></html>';
    $response->getBody()->write($html);

    $formOrigin = (string) parse_url($endpoint, PHP_URL_SCHEME) . '://'
        . (string) parse_url($endpoint, PHP_URL_HOST);
    $port = parse_url($endpoint, PHP_URL_PORT);
    if (is_int($port)) {
        $formOrigin .= ':' . $port;
    }

    return $response
        ->withHeader('Content-Type', 'text/html; charset=utf-8')
        ->withHeader('Cache-Control', 'no-store')
        ->withHeader('Referrer-Policy', 'no-referrer')
        ->withHeader('Content-Security-Policy', "default-src 'none'; base-uri 'none'; form-action {$formOrigin}; script-src 'nonce-{$nonce}'; frame-ancestors 'none'");
});
