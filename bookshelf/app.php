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

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Exception\HttpException;
use Slim\Factory\AppFactory;

if (!getenv('GOOGLE_CLOUD_PROJECT')) {
    throw new Exception('Missing GOOGLE_CLOUD_PROJECT environment variable');
}

require_once __DIR__ . '/vendor/autoload.php';

$app = AppFactory::create();

require __DIR__ . '/routes/web.php';

// Report unexpected exceptions before Slim turns them into an error page.
// Cloud Run sends each line written to stderr to Cloud Logging. The "@type"
// field marks the entry as an error report for Error Reporting.
$app->add(function (Request $request, RequestHandler $handler) {
    try {
        return $handler->handle($request);
    } catch (HttpException $e) {
        // Expected responses such as 404 Not Found are not application errors.
        throw $e;
    } catch (Throwable $e) {
        // PHP-FPM truncates long log lines, so keep the stack trace short.
        $trace = substr($e->getTraceAsString(), 0, 500);
        file_put_contents('php://stderr', json_encode([
            'severity' => 'ERROR',
            '@type' => 'type.googleapis.com/google.devtools.clouderrorreporting.v1beta1.ReportedErrorEvent',
            'message' => sprintf(
                "PHP Notice: %s: %s in %s:%d\nStack trace:\n%s",
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
                $trace
            ),
        // Without this flag, text that is not valid UTF-8 makes json_encode
        // fail and the entry is lost.
        ], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        throw $e;
    }
});

$app->addRoutingMiddleware();

// Show exception details in the browser only when APP_DEBUG is set.
$app->addErrorMiddleware((bool) getenv('APP_DEBUG'), false, false);

return $app;
