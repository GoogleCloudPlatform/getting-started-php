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

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;

require_once __DIR__ . '/BookshelfChecks.php';

/**
 * Runs the Bookshelf checks against the app in this process.
 *
 * Requests are handed straight to the Slim app, with no web server. The app
 * still reads and writes the project's Firestore database and bucket.
 */
class AppTest extends BookshelfChecks
{
    private static $app;

    public static function setUpBeforeClass(): void
    {
        // Use a collection of its own, so the checks can page through every
        // book without meeting books from anywhere else.
        $collectionName = 'books-test-' . time() . '-' . bin2hex(random_bytes(4));
        putenv('FIRESTORE_COLLECTION=' . $collectionName);

        // One book per page, so the checks follow the "More" link.
        putenv('BOOKSHELF_PAGE_SIZE=1');

        self::connect($collectionName);
        self::$app = require __DIR__ . '/../app.php';
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$collection->documents() as $document) {
            $document->reference()->delete();
        }
    }

    protected function send(string $method, string $path, ?array $form = null, ?array $file = null): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost' . $path);
        if ($form !== null) {
            $request = $request->withParsedBody($form);
        }
        if ($file !== null) {
            $upload = isset($file['empty'])
                ? new UploadedFile('', '', null, 0, UPLOAD_ERR_NO_FILE)
                : new UploadedFile($file['path'], $file['name'], $file['type'], filesize($file['path']));
            $request = $request->withUploadedFiles(['image' => $upload]);
        }

        $response = self::$app->handle($request);

        return [
            'status' => $response->getStatusCode(),
            'location' => $response->getHeaderLine('Location') ?: null,
            'contentType' => $response->getHeaderLine('Content-Type'),
            'body' => (string) $response->getBody(),
        ];
    }
}
