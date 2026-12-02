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

use finfo;
use Google\Cloud\Core\Exception\NotFoundException;
use Google\Cloud\Storage\Bucket;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Keeps cover images in a private Cloud Storage bucket.
 *
 * Only the app reads from the bucket. Browsers get a cover from the app, not
 * from Cloud Storage.
 */
final readonly class CoverStore
{
    /**
     * The largest cover the app accepts. This is also the largest upload
     * that PHP accepts by default (upload_max_filesize).
     */
    public const MAX_BYTES = 2 * 1024 * 1024;

    /** The image types the app accepts, and the extension stored for each. */
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    public function __construct(private Bucket $bucket)
    {
    }

    /**
     * Stores an uploaded image and returns the name of the new object.
     *
     * @throws InvalidInputException If the upload is not an acceptable image.
     */
    public function store(UploadedFileInterface $upload): string
    {
        if ($upload->getError() !== UPLOAD_ERR_OK || $upload->getSize() > self::MAX_BYTES) {
            throw new InvalidInputException('Invalid image upload.');
        }
        $contents = (string) $upload->getStream();
        if (strlen($contents) > self::MAX_BYTES) {
            throw new InvalidInputException('Invalid image upload.');
        }

        // Detect the type from the file's contents. The name and type sent by
        // the browser are chosen by the visitor and cannot be trusted.
        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (!is_string($type) || !isset(self::EXTENSIONS[$type])) {
            throw new InvalidInputException('Invalid image upload.');
        }

        // Choose the object name on the server so that an upload can never
        // overwrite another object in the bucket.
        $objectName = bin2hex(random_bytes(16)) . '.' . self::EXTENSIONS[$type];
        $this->bucket->upload($contents, [
            'name' => $objectName,
            'metadata' => ['contentType' => $type],
        ]);

        return $objectName;
    }

    /**
     * Returns the content type of a stored cover, or null if the object name
     * is not one that store() creates.
     *
     * The extension was chosen from the image's detected type when the cover
     * was stored, so it gives the type without a request to Cloud Storage.
     */
    public function contentType(string $objectName): ?string
    {
        if (!preg_match('/^[0-9a-f]{32}\.([a-z]+)$/', $objectName, $match)) {
            return null;
        }
        return array_flip(self::EXTENSIONS)[$match[1]] ?? null;
    }

    /**
     * Opens a stored cover for reading, or returns null if the object is gone
     * or the name is not one that store() creates.
     */
    public function read(string $objectName): ?StreamInterface
    {
        if ($this->contentType($objectName) === null) {
            return null;
        }
        try {
            return $this->bucket->object($objectName)->downloadAsStream();
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * Deletes a stored cover.
     *
     * A name that store() does not create is left alone. A book document
     * that was changed outside the app to name some other object in the
     * bucket cannot make the app delete that object.
     */
    public function delete(string $objectName): void
    {
        if ($this->contentType($objectName) === null) {
            return;
        }
        try {
            $this->bucket->object($objectName)->delete();
        } catch (NotFoundException) {
            // The object is already gone.
        }
    }
}
