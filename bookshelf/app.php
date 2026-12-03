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

use Google\Cloud\Samples\Bookshelf\CrossSiteRequestGuard;
use Google\Cloud\Samples\Bookshelf\ErrorReporter;
use Slim\Factory\AppFactory;

if (!getenv('GOOGLE_CLOUD_PROJECT')) {
    throw new Exception('Missing GOOGLE_CLOUD_PROJECT environment variable');
}

require_once __DIR__ . '/vendor/autoload.php';

$app = AppFactory::create();

require __DIR__ . '/routes/web.php';

// Slim runs the middleware that was added last first. A request passes
// through the error middleware, routing, the cross-site check, and the error
// reporter, and then reaches its route.
$app->add(new ErrorReporter());
$app->add(new CrossSiteRequestGuard($app->getResponseFactory()));
$app->addRoutingMiddleware();

// Show exception details in the browser only when APP_DEBUG is set to a true
// value such as "true" or "1". Values such as "false" and "0" leave it off.
$debug = filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOLEAN);
$app->addErrorMiddleware($debug, false, false);

return $app;
