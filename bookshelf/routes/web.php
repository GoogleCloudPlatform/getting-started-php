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

use Google\Cloud\Core\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

$projectId = getenv('GOOGLE_CLOUD_PROJECT');
$collectionName = getenv('FIRESTORE_COLLECTION') ?: 'books';

// The form fields a visitor can set. Anything else is rejected.
$bookFields = ['title', 'author', 'published_date', 'description'];

// Cover images are limited to these content types and this size.
$imageTypes = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
];
$maxImageBytes = 5 * 1024 * 1024;

# [START bookshelf_firestore_client]
// Use the client library to call Firestore
use Google\Cloud\Firestore\FirestoreClient;

$firestore = new FirestoreClient([
    'projectId' => $projectId,
]);
$collection =  $firestore->collection($collectionName);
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

/**
 * Renders a view from resources/views inside the base layout.
 *
 * The views are plain PHP files. Each one must escape every value it prints.
 */
$view = function (Response $response, string $name, array $data = []): Response {
    $render = function (string $file, array $vars): string {
        extract($vars);
        ob_start();
        try {
            require __DIR__ . '/../resources/views/' . $file . '.php';
            return ob_get_clean();
        } catch (Throwable $e) {
            // Discard the partly rendered page so it is not sent with the error.
            ob_end_clean();
            throw $e;
        }
    };
    $response->getBody()->write($render('base', ['content' => $render($name, $data)]));
    return $response;
};

$redirect = function (Response $response, string $path, int $status = 302): Response {
    return $response->withHeader('Location', $path)->withStatus($status);
};

$error = function (Response $response, int $status, string $message): Response {
    $response->getBody()->write($message);
    return $response->withHeader('Content-Type', 'text/plain; charset=utf-8')->withStatus($status);
};

/**
 * Returns the book stored in a Firestore document as an array.
 *
 * A document only has the fields that were written to it, so a book without a
 * cover has no image field. Reading through this array avoids asking the
 * document for a field that does not exist.
 */
$book = function ($snapshot): array {
    return ['id' => $snapshot->id()] + $snapshot->data();
};

/**
 * Returns the submitted book fields, or null if the form is not acceptable.
 *
 * Only the fields in $bookFields are accepted, and only as text. This keeps a
 * visitor from setting server-managed fields such as the cover's object name.
 */
$bookData = function (Request $request) use ($bookFields): ?array {
    $form = $request->getParsedBody() ?? [];
    if (!is_array($form) || array_diff(array_keys($form), $bookFields)) {
        return null;
    }
    foreach ($form as $value) {
        if (!is_string($value)) {
            return null;
        }
    }
    return $form;
};

/**
 * Stores an uploaded cover image in Cloud Storage.
 *
 * Returns the new object's name, null if no file was chosen, or false if the
 * upload is not an acceptable image.
 */
$storeCover = function (Request $request) use ($gcsBucket, $imageTypes, $maxImageBytes) {
    $image = $request->getUploadedFiles()['image'] ?? null;
    if (!$image instanceof UploadedFileInterface || $image->getError() === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($image->getError() !== UPLOAD_ERR_OK || $image->getSize() > $maxImageBytes) {
        return false;
    }
    $contents = (string) $image->getStream();
    if (strlen($contents) > $maxImageBytes) {
        return false;
    }

    // Detect the type from the file's contents. The name and type sent by the
    // browser are chosen by the visitor and cannot be trusted.
    $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
    if (!isset($imageTypes[$type])) {
        return false;
    }

    // Choose the object name on the server so that an upload can never
    // overwrite another object in the bucket.
    $objectName = bin2hex(random_bytes(16)) . '.' . $imageTypes[$type];
    $gcsBucket->upload($contents, [
        'name' => $objectName,
        'metadata' => ['contentType' => $type],
    ]);

    return $objectName;
};

$deleteCover = function (?string $objectName) use ($gcsBucket): void {
    if (!$objectName) {
        return;
    }
    try {
        $gcsBucket->object($objectName)->delete();
    } catch (NotFoundException $e) {
        // The object is already gone.
    }
};

// Firestore generates document IDs from letters and digits. Matching that
// here keeps other characters out of document paths.
$bookId = '{bookId:[A-Za-z0-9]+}';

/**
 * The Bookshelf homepage, displaying a paginated list of books.
 */
$app->get('/', function (Request $request, Response $response) use ($collection, $view, $book) {
    $pageSize = (int) (getenv('BOOKSHELF_PAGE_SIZE') ?: 10);
    $query = $collection->orderBy('title')->limit($pageSize);
    $token = $request->getQueryParams()['page_token'] ?? '';
    if (is_string($token) && preg_match('/^[A-Za-z0-9]+$/', $token)) {
        $lastBook = $collection->document($token)->snapshot();
        if ($lastBook->exists()) {
            $query = $query->startAfter($lastBook);
        }
    }

    $books = [];
    foreach ($query->documents() as $snapshot) {
        $books[] = $book($snapshot);
    }

    return $view($response, 'list', [
        'books' => $books,
        // A full page means there might be more books after the last one.
        'nextPageToken' => count($books) === $pageSize ? end($books)['id'] : null,
    ]);
});

/**
 * A page displaying a form for creating a book.
 */
$app->get('/books/add', function (Request $request, Response $response) use ($view) {
    return $view($response, 'form', ['action' => 'Add', 'book' => []]);
});

/**
 * Receives form data and creates a book in the Firestore collection.
 */
$app->post('/books/add', function (Request $request, Response $response) use (
    $collection,
    $bookFields,
    $bookData,
    $storeCover,
    $redirect,
    $error
) {
    $data = $bookData($request);
    if ($data === null) {
        return $error($response, 400, 'Unsupported form field.');
    }
    $cover = $storeCover($request);
    if ($cover === false) {
        return $error($response, 400, 'Invalid image upload.');
    }

    // Store every book field, so that each book document has the same shape.
    $data += array_fill_keys($bookFields, '');
    if ($cover) {
        $data['image_object_name'] = $cover;
    }

    $bookRef = $collection->newDocument();
    $bookRef->set($data);

    return $redirect($response, '/books/' . $bookRef->id());
});

/**
 * Page for viewing the details of a specific book.
 */
$app->get("/books/$bookId", function (Request $request, Response $response, array $args) use (
    $collection,
    $view,
    $book,
    $error
) {
    $bookId = $args['bookId'];

    # [START bookshelf_firestore_client_get_book]
    $bookRef = $collection->document($bookId);
    $snapshot = $bookRef->snapshot();
    # [END bookshelf_firestore_client_get_book]

    if (!$snapshot->exists()) {
        return $error($response, 404, 'Book not found.');
    }

    return $view($response, 'show', ['book' => $book($snapshot)]);
});

/**
 * Sends a book's cover image from Cloud Storage to the browser.
 *
 * The bucket stays private. Only the app reads from it, and only objects that
 * the app stored as a book's cover can be requested.
 */
$app->get("/books/$bookId/image", function (Request $request, Response $response, array $args) use (
    $collection,
    $gcsBucket,
    $imageTypes,
    $book,
    $error
) {
    $snapshot = $collection->document($args['bookId'])->snapshot();
    $objectName = $snapshot->exists() ? ($book($snapshot)['image_object_name'] ?? null) : null;

    // Send only objects named the way this app names covers. The extension
    // was chosen from the image's detected type when the cover was stored, so
    // it gives the content type without another request to Cloud Storage.
    $typesByExtension = array_flip($imageTypes);
    if (!is_string($objectName)
        || !preg_match('/^[0-9a-f]{32}\.([a-z]+)$/', $objectName, $match)
        || !isset($typesByExtension[$match[1]])
    ) {
        return $error($response, 404, 'Image not found.');
    }

    try {
        $image = $gcsBucket->object($objectName)->downloadAsStream();
    } catch (NotFoundException $e) {
        return $error($response, 404, 'Image not found.');
    }

    return $response
        ->withHeader('Content-Type', $typesByExtension[$match[1]])
        // Tell the browser to treat the response as this image type only.
        ->withHeader('X-Content-Type-Options', 'nosniff')
        ->withBody($image);
});

/**
 * Page for editing a specific book.
 */
$app->get("/books/$bookId/edit", function (Request $request, Response $response, array $args) use (
    $collection,
    $view,
    $book,
    $error
) {
    $snapshot = $collection->document($args['bookId'])->snapshot();
    if (!$snapshot->exists()) {
        return $error($response, 404, 'Book not found.');
    }

    return $view($response, 'form', ['action' => 'Edit', 'book' => $book($snapshot)]);
});

/**
 * Receives form data and updates a book in the Firestore collection.
 */
$app->post("/books/$bookId/edit", function (Request $request, Response $response, array $args) use (
    $collection,
    $book,
    $bookData,
    $storeCover,
    $deleteCover,
    $redirect,
    $error
) {
    $bookRef = $collection->document($args['bookId']);
    $snapshot = $bookRef->snapshot();
    if (!$snapshot->exists()) {
        return $error($response, 404, 'Book not found.');
    }

    $data = $bookData($request);
    if ($data === null) {
        return $error($response, 400, 'Unsupported form field.');
    }
    $cover = $storeCover($request);
    if ($cover === false) {
        return $error($response, 400, 'Invalid image upload.');
    }
    if ($cover) {
        $data['image_object_name'] = $cover;
    }

    // Merge, so that fields missing from the form keep their stored values.
    if ($data) {
        $bookRef->set($data, ['merge' => true]);
    }

    // The previous cover is no longer referenced by any book.
    if ($cover) {
        $deleteCover($book($snapshot)['image_object_name'] ?? null);
    }

    return $redirect($response, '/books/' . $bookRef->id());
});

/**
 * Deletes a book from the Firestore collection, and its cover image.
 */
$app->post("/books/$bookId/delete", function (Request $request, Response $response, array $args) use (
    $collection,
    $book,
    $deleteCover,
    $redirect,
    $error
) {
    $bookRef = $collection->document($args['bookId']);
    $snapshot = $bookRef->snapshot();
    if (!$snapshot->exists()) {
        return $error($response, 404, 'Book not found.');
    }

    $bookRef->delete();

    // Delete only the object this app stored for the book. The name was
    // generated on the server when the cover was uploaded.
    $deleteCover($book($snapshot)['image_object_name'] ?? null);

    return $redirect($response, '/', 303);
});

/**
 * Writes an entry of severity NOTICE to Cloud Logging.
 *
 * Cloud Run sends each line written to stderr to Cloud Logging, and reads the
 * severity and message from a line that is a JSON object.
 */
$app->get('/logs', function (Request $request, Response $response) use ($redirect) {
    file_put_contents('php://stderr', json_encode([
        'severity' => 'NOTICE',
        'message' => 'Hey, you triggered a custom log entry. Good job!',
    ]) . "\n");

    return $redirect($response, '/');
});

/**
 * Throws an exception, to show how errors are reported.
 */
$app->get('/errors', function (Request $request, Response $response) {
    throw new \Exception('This is an intentional exception.');
});
