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
use Psr\Http\Message\UploadedFileInterface;

/**
 * Handles the requests for the book pages.
 *
 * Each public method is the handler of one route in routes/web.php.
 */
final readonly class BookController
{
    /** The number of books on one page of the list. */
    private const PAGE_SIZE = 10;

    public function __construct(
        private BookRepository $books,
        private CoverStore $covers,
        private View $view,
    ) {
    }

    /**
     * The homepage: one page of the list of books.
     */
    public function index(Request $request, Response $response): Response
    {
        // The page token is the ID of the last book on the previous page.
        $token = $request->getQueryParams()['page_token'] ?? null;
        $after = is_string($token) && preg_match('/^[A-Za-z0-9]+$/', $token) ? $token : null;

        $books = $this->books->page(self::PAGE_SIZE, $after);
        $lastBook = end($books);

        return $this->view->render($response, 'list', [
            'books' => $books,
            // A full page means there might be more books after the last one.
            'nextPageToken' => $lastBook && count($books) === self::PAGE_SIZE ? $lastBook->id : null,
        ]);
    }

    /**
     * The form for adding a book.
     */
    public function addForm(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'form', ['action' => 'Add', 'book' => new Book()]);
    }

    /**
     * Creates a book from the submitted form.
     */
    public function add(Request $request, Response $response): Response
    {
        try {
            $fields = $this->formFields($request);
            $upload = $this->uploadedCover($request);
            if ($upload !== null) {
                $fields[Book::COVER_FIELD] = $this->covers->store($upload);
            }
        } catch (InvalidInputException $e) {
            return $this->text($response, 400, $e->getMessage());
        }

        // Store every book field, so that each book document has the same shape.
        $fields += array_fill_keys(array_keys(Book::FIELD_LIMITS), '');

        return $this->redirect($response, '/books/' . $this->books->add($fields));
    }

    /**
     * The page for one book.
     *
     * @param array{bookId: string} $args
     */
    public function show(Request $request, Response $response, array $args): Response
    {
        $book = $this->books->find($args['bookId']);
        if ($book === null) {
            return $this->text($response, 404, 'Book not found.');
        }

        return $this->view->render($response, 'show', ['book' => $book]);
    }

    /**
     * Sends a book's cover image from Cloud Storage to the browser.
     *
     * @param array{bookId: string} $args
     */
    public function image(Request $request, Response $response, array $args): Response
    {
        // Send only an object that the app stored as a cover. A book that
        // names some other object does not make that object readable.
        $objectName = $this->books->find($args['bookId'])?->coverObjectName;
        $type = $objectName !== null ? $this->covers->contentType($objectName) : null;
        $image = $type !== null ? $this->covers->read($objectName) : null;
        if ($image === null) {
            return $this->text($response, 404, 'Image not found.');
        }

        return $response
            ->withHeader('Content-Type', $type)
            // Tell the browser to treat the response as this image type only.
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withBody($image);
    }

    /**
     * The form for editing a book.
     *
     * @param array{bookId: string} $args
     */
    public function editForm(Request $request, Response $response, array $args): Response
    {
        $book = $this->books->find($args['bookId']);
        if ($book === null) {
            return $this->text($response, 404, 'Book not found.');
        }

        return $this->view->render($response, 'form', ['action' => 'Edit', 'book' => $book]);
    }

    /**
     * Changes a book from the submitted form.
     *
     * @param array{bookId: string} $args
     */
    public function edit(Request $request, Response $response, array $args): Response
    {
        $book = $this->books->find($args['bookId']);
        if ($book === null) {
            return $this->text($response, 404, 'Book not found.');
        }

        try {
            $fields = $this->formFields($request);
            $upload = $this->uploadedCover($request);
            if ($upload !== null) {
                $fields[Book::COVER_FIELD] = $this->covers->store($upload);
            }
        } catch (InvalidInputException $e) {
            return $this->text($response, 400, $e->getMessage());
        }

        // Fields missing from the form keep their stored values.
        $this->books->update($book->id, $fields);

        // After a new cover is stored, no book refers to the previous one.
        if ($upload !== null && $book->coverObjectName !== null) {
            $this->covers->delete($book->coverObjectName);
        }

        return $this->redirect($response, '/books/' . $book->id);
    }

    /**
     * Deletes a book and its cover image.
     *
     * @param array{bookId: string} $args
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $book = $this->books->find($args['bookId']);
        if ($book === null) {
            return $this->text($response, 404, 'Book not found.');
        }

        $this->books->delete($book->id);

        // Delete only the object that the app stored for this book.
        if ($book->coverObjectName !== null) {
            $this->covers->delete($book->coverObjectName);
        }

        return $this->redirect($response, '/', 303);
    }

    /**
     * Returns the book fields in the submitted form.
     *
     * Only the fields of the form are accepted, and only as text. This keeps
     * a visitor from setting fields that the app manages, such as the name of
     * the cover's object.
     *
     * @return array<string, string>
     * @throws InvalidInputException If the form has anything else.
     */
    private function formFields(Request $request): array
    {
        $form = $request->getParsedBody() ?? [];
        if (!is_array($form)) {
            throw new InvalidInputException('Unsupported form.');
        }

        $fields = [];
        foreach ($form as $name => $value) {
            if (!isset(Book::FIELD_LIMITS[$name]) || !is_string($value)) {
                throw new InvalidInputException('Unsupported form field.');
            }
            if (strlen($value) > Book::FIELD_LIMITS[$name]) {
                throw new InvalidInputException('A form field is too long.');
            }
            $fields[$name] = $value;
        }
        return $fields;
    }

    /**
     * Returns the uploaded cover, or null if the visitor did not choose a file.
     */
    private function uploadedCover(Request $request): ?UploadedFileInterface
    {
        $upload = $request->getUploadedFiles()['image'] ?? null;
        if (!$upload instanceof UploadedFileInterface || $upload->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return $upload;
    }

    private function redirect(Response $response, string $path, int $status = 302): Response
    {
        return $response->withHeader('Location', $path)->withStatus($status);
    }

    private function text(Response $response, int $status, string $message): Response
    {
        $response->getBody()->write($message);
        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8')->withStatus($status);
    }
}
