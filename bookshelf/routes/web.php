<?php
/*
 * Copyright 2019 Google LLC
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

// NOTE: This is a demo app for a tutorial, not a production app. It has no
// sign-in, so anyone who can reach it can add, change, and delete books.
// Deploy it so that only you can reach it. A production app would also need
// user accounts, permissions, and limits on how much each user can upload.

use Google\Cloud\Samples\Bookshelf\BookController;
use Google\Cloud\Samples\Bookshelf\BookRepository;
use Google\Cloud\Samples\Bookshelf\CoverStore;
use Google\Cloud\Samples\Bookshelf\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

$projectId = getenv('GOOGLE_CLOUD_PROJECT');
$databaseId = getenv('FIRESTORE_DATABASE') ?: '(default)';
$collectionName = getenv('FIRESTORE_COLLECTION') ?: 'books';

# [START bookshelf_firestore_client]
// Use the client library to call Firestore
use Google\Cloud\Firestore\FirestoreClient;

$firestore = new FirestoreClient([
    'projectId' => $projectId,
    'database' => $databaseId,
]);
$collection = $firestore->collection($collectionName);
# [END bookshelf_firestore_client]

# [START bookshelf_cloud_storage_client]
// Use the client library to call Cloud Storage
use Google\Cloud\Storage\StorageClient;

$storage = new StorageClient([
    'projectId' => $projectId,
]);
$bucketId = $projectId . '_bucket';
$gcsBucket = $storage->bucket($bucketId);
# [END bookshelf_cloud_storage_client]

$controller = new BookController(
    new BookRepository($collection),
    new CoverStore($gcsBucket),
    new View(__DIR__ . '/../resources/views'),
);

// Firestore generates document IDs from letters and digits. Matching that
// here keeps other characters out of document paths.
$bookId = '{bookId:[A-Za-z0-9]+}';

$app->get('/', $controller->index(...));
$app->get('/books/add', $controller->addForm(...));
$app->post('/books/add', $controller->add(...));
$app->get("/books/$bookId", $controller->show(...));
$app->get("/books/$bookId/image", $controller->image(...));
$app->get("/books/$bookId/edit", $controller->editForm(...));
$app->post("/books/$bookId/edit", $controller->edit(...));
$app->post("/books/$bookId/delete", $controller->delete(...));

/**
 * Writes an entry of severity NOTICE to Cloud Logging.
 *
 * Cloud Run sends each line written to stderr to Cloud Logging, and reads the
 * severity and message from a line that is a JSON object.
 */
$app->get('/logs', static function (Request $request, Response $response): Response {
    file_put_contents('php://stderr', json_encode([
        'severity' => 'NOTICE',
        'message' => 'Hey, you triggered a custom log entry. Good job!',
    ]) . "\n");

    return $response->withHeader('Location', '/')->withStatus(302);
});

/**
 * Throws an exception, to show how errors are reported.
 */
$app->get('/errors', static function (): never {
    throw new Exception('This is an intentional exception.');
});
