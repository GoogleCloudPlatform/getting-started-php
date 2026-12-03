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

use Google\Cloud\Firestore\DocumentSnapshot;

/**
 * One book, as stored in a Firestore document.
 */
final readonly class Book
{
    /**
     * The fields a visitor can set from the form, and the longest value each
     * one accepts, in bytes.
     */
    public const FIELD_LIMITS = [
        'title' => 200,
        'author' => 200,
        'published_date' => 100,
        'description' => 5000,
    ];

    /** The field that holds the name of the cover image's object. */
    public const COVER_FIELD = 'image_object_name';

    public function __construct(
        public string $id = '',
        public string $title = '',
        public string $author = '',
        public string $publishedDate = '',
        public string $description = '',
        public ?string $coverObjectName = null,
    ) {
    }

    public static function fromSnapshot(DocumentSnapshot $snapshot): self
    {
        // A document only has the fields that were written to it, so read
        // each field from the array and fall back when it is missing.
        $data = $snapshot->data();
        $text = static fn (string $field): string => is_string($data[$field] ?? null) ? $data[$field] : '';
        $cover = $data[self::COVER_FIELD] ?? null;

        return new self(
            id: $snapshot->id(),
            title: $text('title'),
            author: $text('author'),
            publishedDate: $text('published_date'),
            description: $text('description'),
            coverObjectName: is_string($cover) && $cover !== '' ? $cover : null,
        );
    }
}
