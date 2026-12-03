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

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Exception\HttpException;
use Throwable;

/**
 * Reports unexpected exceptions to Error Reporting.
 *
 * Cloud Run sends each line written to stderr to Cloud Logging. A line that
 * is a JSON object becomes a structured log entry, and the "@type" field
 * marks the entry as an error report.
 */
final class ErrorReporter implements MiddlewareInterface
{
    public function process(Request $request, RequestHandler $handler): Response
    {
        try {
            return $handler->handle($request);
        } catch (HttpException $e) {
            // Expected responses such as 404 Not Found are not application errors.
            throw $e;
        } catch (Throwable $e) {
            $this->report($e);
            throw $e;
        }
    }

    private function report(Throwable $e): void
    {
        // PHP-FPM truncates long log lines, so keep the stack trace short.
        $trace = substr($e->getTraceAsString(), 0, 500);

        // Write the message the way PHP writes an error with a stack trace,
        // which is a layout that Error Reporting reads.
        $message = sprintf(
            "PHP Notice: %s: %s in %s:%d\nStack trace:\n%s",
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
            $trace
        );

        // Without JSON_INVALID_UTF8_SUBSTITUTE, text that is not valid UTF-8
        // makes json_encode fail and the entry is lost.
        file_put_contents('php://stderr', json_encode([
            'severity' => 'ERROR',
            '@type' => 'type.googleapis.com/google.devtools.clouderrorreporting.v1beta1.ReportedErrorEvent',
            'message' => $message,
        ], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }
}
