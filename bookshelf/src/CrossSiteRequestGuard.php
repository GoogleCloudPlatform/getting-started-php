<?php
/*
 * Copyright 2026 Google LLC
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *   http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

declare(strict_types=1);

namespace Google\Cloud\Samples\Bookshelf;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Refuses requests that change data when another website sent them.
 *
 * Without this check, a page on any website could submit the app's forms from
 * a visitor's browser (cross-site request forgery). Browsers say where a
 * request came from in the Sec-Fetch-Site and Origin headers, and a web page
 * cannot change those headers. The check needs no session, cookie, or secret.
 */
final readonly class CrossSiteRequestGuard implements MiddlewareInterface
{
    /** Methods that only read data. */
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(private ResponseFactoryInterface $responseFactory)
    {
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        if (in_array($request->getMethod(), self::SAFE_METHODS, true) || $this->isFromThisSite($request)) {
            return $handler->handle($request);
        }

        $response = $this->responseFactory->createResponse(403);
        $response->getBody()->write('Cross-site request refused.');
        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    private function isFromThisSite(Request $request): bool
    {
        // Current browsers send Sec-Fetch-Site. "same-origin" is a page of
        // this app, and "none" is the visitor (an address typed, a bookmark).
        $site = $request->getHeaderLine('Sec-Fetch-Site');
        if ($site !== '') {
            return $site === 'same-origin' || $site === 'none';
        }

        // Older browsers send only Origin. A request with neither header is
        // not from a browser (for example, curl), so it is not a forgery.
        $origin = $request->getHeaderLine('Origin');
        if ($origin === '') {
            return true;
        }

        // Compare the host and port of the sending page with the host and
        // port that the request was sent to. Slim drops the port from the
        // Host header, so prefer the header as the web server received it.
        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['host'])) {
            return false;
        }
        $originHost = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $requestHost = $request->getServerParams()['HTTP_HOST'] ?? $request->getHeaderLine('Host');

        return is_string($requestHost) && strcasecmp($originHost, $requestHost) === 0;
    }
}
