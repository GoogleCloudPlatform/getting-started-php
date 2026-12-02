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

use Google\Cloud\Firestore\CollectionReference;

/**
 * Reads and writes books in a Firestore collection.
 */
final readonly class BookRepository
{
    public function __construct(private CollectionReference $collection)
    {
    }

    /**
     * Returns the book with this ID, or null if there is none.
     */
    public function find(string $bookId): ?Book
    {
        # [START bookshelf_firestore_client_get_book]
        $bookRef = $this->collection->document($bookId);
        $snapshot = $bookRef->snapshot();
        # [END bookshelf_firestore_client_get_book]

        return $snapshot->exists() ? Book::fromSnapshot($snapshot) : null;
    }

    /**
     * Returns up to $size books in title order.
     *
     * @param string|null $afterBookId Start after this book, to get the next
     *                                 page of the list.
     * @return Book[]
     */
    public function page(int $size, ?string $afterBookId = null): array
    {
        $query = $this->collection->orderBy('title')->limit($size);
        if ($afterBookId !== null) {
            $lastBook = $this->collection->document($afterBookId)->snapshot();
            if ($lastBook->exists()) {
                $query = $query->startAfter($lastBook);
            }
        }

        $books = [];
        foreach ($query->documents() as $snapshot) {
            $books[] = Book::fromSnapshot($snapshot);
        }
        return $books;
    }

    /**
     * Creates a book and returns its ID.
     *
     * @param array<string, string> $fields Field names and values to store.
     */
    public function add(array $fields): string
    {
        $bookRef = $this->collection->newDocument();
        $bookRef->set($fields);
        return $bookRef->id();
    }

    /**
     * Changes the given fields of a book and keeps its other fields.
     *
     * @param array<string, string> $fields Field names and values to store.
     */
    public function update(string $bookId, array $fields): void
    {
        if ($fields !== []) {
            $this->collection->document($bookId)->set($fields, ['merge' => true]);
        }
    }

    public function delete(string $bookId): void
    {
        $this->collection->document($bookId)->delete();
    }
}
