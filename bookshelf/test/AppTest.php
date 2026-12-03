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

use Slim\App;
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
    private static App $app;

    public static function setUpBeforeClass(): void
    {
        // Use a collection of its own, so the checks can page through every
        // book without meeting books from anywhere else.
        $collectionName = 'books-test-' . time() . '-' . bin2hex(random_bytes(4));
        putenv('FIRESTORE_COLLECTION=' . $collectionName);
        putenv('APP_DEBUG');

        self::connect($collectionName);
        self::$app = require __DIR__ . '/../app.php';
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$collection->documents() as $document) {
            $document->reference()->delete();
        }
    }

    protected function origin(): string
    {
        return 'http://localhost:8080';
    }

    protected function send(
        string $method,
        string $path,
        ?array $form = null,
        ?array $file = null,
        array $headers = []
    ): array {
        return $this->sendTo(self::$app, $method, $path, $form, $file, $headers);
    }

    private function sendTo(
        App $app,
        string $method,
        string $path,
        ?array $form = null,
        ?array $file = null,
        array $headers = []
    ): array {
        // HTTP_HOST is the Host header as a web server passes it to PHP.
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, 'http://localhost:8080' . $path, ['HTTP_HOST' => 'localhost:8080']);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($form !== null) {
            $request = $request->withParsedBody($form);
        }
        if ($file !== null) {
            $upload = isset($file['empty'])
                ? new UploadedFile('', '', null, 0, UPLOAD_ERR_NO_FILE)
                : new UploadedFile($file['path'], $file['name'], $file['type'], filesize($file['path']));
            $request = $request->withUploadedFiles(['image' => $upload]);
        }

        $response = $app->handle($request);

        return [
            'status' => $response->getStatusCode(),
            'location' => $response->getHeaderLine('Location') ?: null,
            'contentType' => $response->getHeaderLine('Content-Type'),
            'body' => (string) $response->getBody(),
        ];
    }

    /**
     * The error page shows the exception only when APP_DEBUG is a true value.
     */
    public function testErrorDetailsFollowAppDebug(): void
    {
        $shown = [];
        try {
            foreach (['', '0', 'false', 'off', '1', 'true'] as $value) {
                putenv('APP_DEBUG=' . $value);
                $body = $this->sendTo(require __DIR__ . '/../app.php', 'GET', '/errors')['body'];
                $shown[$value] = str_contains($body, 'This is an intentional exception.');
            }
        } finally {
            putenv('APP_DEBUG');
        }

        $this->assertSame(
            ['' => false, '0' => false, 'false' => false, 'off' => false, '1' => true, 'true' => true],
            $shown
        );
    }
}
