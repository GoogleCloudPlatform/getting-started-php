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

use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageClient;
use PHPUnit\Framework\TestCase;

/**
 * Checks of what the Bookshelf app does, written against HTTP requests and
 * responses only.
 *
 * AppTest runs them against the app in this process. DeployedTest runs the
 * same checks against a deployed copy. Both use the project's real Firestore
 * database and Cloud Storage bucket.
 */
abstract class BookshelfChecks extends TestCase
{
    protected static CollectionReference $collection;
    protected static Bucket $bucket;

    /** @var string[] IDs of books to remove after each test. */
    private array $bookIds = [];

    /** @var string[] Names of objects to remove after each test. */
    private array $objectNames = [];

    /** @var string[] Temporary files to remove after each test. */
    private array $tempFiles = [];

    /**
     * Sends one request to the app.
     *
     * @param array|null $form    Form fields to post.
     * @param array|null $file    The "image" upload: ['path', 'name', 'type'],
     *                            or ['empty' => true] for a file input left
     *                            empty.
     * @param array      $headers Extra request headers, by name.
     * @return array ['status' => int, 'location' => ?string,
     *                'contentType' => string, 'body' => string]
     */
    abstract protected function send(
        string $method,
        string $path,
        ?array $form = null,
        ?array $file = null,
        array $headers = []
    ): array;

    /**
     * Returns the origin of the app's own pages, as a browser sends it in the
     * Origin header. For example: https://bookshelf.example.com
     */
    abstract protected function origin(): string;

    protected static function connect(string $collectionName): void
    {
        $projectId = getenv('GOOGLE_CLOUD_PROJECT');
        if (!$projectId) {
            self::fail('Set the GOOGLE_CLOUD_PROJECT environment variable.');
        }
        $firestore = new FirestoreClient([
            'projectId' => $projectId,
            // The same setting that the app reads.
            'database' => getenv('FIRESTORE_DATABASE') ?: '(default)',
        ]);
        self::$collection = $firestore->collection($collectionName);
        self::$bucket = (new StorageClient(['projectId' => $projectId]))->bucket($projectId . '_bucket');
    }

    protected function tearDown(): void
    {
        foreach ($this->bookIds as $id) {
            $doc = self::$collection->document($id);
            $snapshot = $doc->snapshot();
            if ($snapshot->exists()) {
                $this->objectNames[] = $snapshot->data()['image_object_name'] ?? null;
                $doc->delete();
            }
        }
        foreach (array_filter($this->objectNames) as $name) {
            $object = self::$bucket->object($name);
            if ($object->exists()) {
                $object->delete();
            }
        }
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
    }

    private function addBook(array $form, ?array $file = null, array $headers = []): string
    {
        $response = $this->send('POST', '/books/add', $form, $file, $headers);
        $this->assertSame(302, $response['status'], $response['body']);
        $this->assertMatchesRegularExpression('#^/books/[A-Za-z0-9]+$#', (string) $response['location']);
        $id = basename((string) $response['location']);
        $this->bookIds[] = $id;
        return $id;
    }

    private function storedObjectName(string $bookId): ?string
    {
        return self::$collection->document($bookId)->snapshot()->data()['image_object_name'] ?? null;
    }

    private function cover(): array
    {
        return ['path' => __DIR__ . '/../images/moby-dick.jpg', 'name' => 'cover.jpg', 'type' => 'image/jpeg'];
    }

    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bookshelf');
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;
        return $path;
    }

    private function uniqueTitle(string $label): string
    {
        return sprintf('%s %s', $label, bin2hex(random_bytes(6)));
    }

    /**
     * Follows the "More" links from the home page until a page contains $text.
     * Fails if any page is not a 200.
     */
    private function listContains(string $text): bool
    {
        $path = '/';
        for ($page = 0; $page < 200; $page++) {
            $response = $this->send('GET', $path);
            $this->assertSame(200, $response['status'], "GET $path");
            if (str_contains($response['body'], $text)) {
                return true;
            }
            if (!preg_match('/href="\?page_token=([A-Za-z0-9]+)"/', $response['body'], $match)) {
                return false;
            }
            $path = '/?page_token=' . $match[1];
        }
        return false;
    }

    public function testHomePage(): void
    {
        $response = $this->send('GET', '/');
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Add book', $response['body']);
    }

    public function testAddForm(): void
    {
        $response = $this->send('GET', '/books/add');
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('name="title"', $response['body']);
        $this->assertStringNotContainsString('image_url', $response['body']);
    }

    public function testBookWithoutCover(): void
    {
        $title = $this->uniqueTitle('No cover');
        $id = $this->addBook([
            'title' => $title,
            'author' => 'Dr. Seuss',
            'published_date' => '1957-01-01',
            'description' => '',
        ]);

        $show = $this->send('GET', "/books/$id");
        $this->assertSame(200, $show['status'], $show['body']);
        $this->assertStringContainsString($title, $show['body']);
        $this->assertStringContainsString('Dr. Seuss', $show['body']);
        $this->assertStringNotContainsString("/books/$id/image", $show['body']);

        $this->assertTrue($this->listContains($title), 'The book is in the list.');
        $this->assertSame(200, $this->send('GET', "/books/$id/edit")['status']);
        $this->assertSame(404, $this->send('GET', "/books/$id/image")['status']);

        $delete = $this->send('POST', "/books/$id/delete");
        $this->assertSame(303, $delete['status'], $delete['body']);
        $this->assertSame(404, $this->send('GET', "/books/$id")['status']);
    }

    public function testUnknownBook(): void
    {
        $this->assertSame(404, $this->send('GET', '/books/doesNotExist123')['status']);
        $this->assertSame(404, $this->send('GET', '/books/doesNotExist123/edit')['status']);
        $this->assertSame(404, $this->send('GET', '/books/doesNotExist123/image')['status']);
        $this->assertSame(404, $this->send('POST', '/books/doesNotExist123/edit', ['title' => 'x'])['status']);
        $this->assertSame(404, $this->send('POST', '/books/doesNotExist123/delete')['status']);
    }

    public function testEditKeepsOtherFields(): void
    {
        $id = $this->addBook(['title' => $this->uniqueTitle('Before'), 'author' => 'Original Author']);
        $newTitle = $this->uniqueTitle('After');

        $edit = $this->send('POST', "/books/$id/edit", ['title' => $newTitle, 'description' => '**New**']);
        $this->assertSame(302, $edit['status'], $edit['body']);
        $this->assertSame("/books/$id", $edit['location']);

        $show = $this->send('GET', "/books/$id");
        $this->assertStringContainsString($newTitle, $show['body']);
        $this->assertStringContainsString('**New**', $show['body']);
        $this->assertStringContainsString('Original Author', $show['body']);
    }

    public function testCoverUpload(): void
    {
        $id = $this->addBook(['title' => $this->uniqueTitle('With cover')], $this->cover());

        $show = $this->send('GET', "/books/$id");
        $this->assertSame(200, $show['status']);
        $this->assertStringContainsString("src=\"/books/$id/image\"", $show['body']);

        $image = $this->send('GET', "/books/$id/image");
        $this->assertSame(200, $image['status']);
        $this->assertStringStartsWith('image/jpeg', $image['contentType']);
        $this->assertSame(md5_file($this->cover()['path']), md5($image['body']));

        // The object name is chosen by the server, not taken from the upload.
        $objectName = (string) $this->storedObjectName($id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', $objectName);
        $this->assertTrue(self::$bucket->object($objectName)->exists());

        $this->assertSame(303, $this->send('POST', "/books/$id/delete")['status']);
        $this->assertFalse(self::$bucket->object($objectName)->exists(), 'Deleting a book deletes its cover.');
    }

    public function testImageRouteWhenTheObjectIsGone(): void
    {
        $id = $this->addBook(['title' => $this->uniqueTitle('Cover removed')], $this->cover());
        self::$bucket->object((string) $this->storedObjectName($id))->delete();

        $this->assertSame(404, $this->send('GET', "/books/$id/image")['status']);
        $this->assertSame(200, $this->send('GET', "/books/$id")['status']);
    }

    /**
     * The image route sends covers only. A book that names some other object
     * in the bucket does not make that object readable.
     */
    public function testImageRouteSendsOnlyCovers(): void
    {
        $other = 'bookshelf-check-' . bin2hex(random_bytes(6)) . '.txt';
        self::$bucket->upload('not a cover', ['name' => $other]);
        $this->objectNames[] = $other;

        $doc = self::$collection->newDocument();
        $doc->set(['title' => $this->uniqueTitle('Names another object'), 'image_object_name' => $other]);
        $id = $doc->id();
        $this->bookIds[] = $id;

        $image = $this->send('GET', "/books/$id/image");
        $this->assertSame(404, $image['status']);
        $this->assertStringNotContainsString('not a cover', $image['body']);
    }

    /**
     * The app deletes covers only. Deleting a book that names some other
     * object in the bucket, or giving that book a new cover, leaves the other
     * object in place.
     */
    public function testLeavesObjectsThatAreNotCoversInPlace(): void
    {
        $other = 'bookshelf-check-' . bin2hex(random_bytes(6)) . '.txt';
        self::$bucket->upload('not a cover', ['name' => $other]);
        $this->objectNames[] = $other;

        foreach (['delete the book', 'replace the cover'] as $action) {
            $doc = self::$collection->newDocument();
            $doc->set(['title' => $this->uniqueTitle('Names another object'), 'image_object_name' => $other]);
            $id = $doc->id();
            $this->bookIds[] = $id;

            if ($action === 'delete the book') {
                $this->assertSame(303, $this->send('POST', "/books/$id/delete")['status']);
                $this->assertSame(404, $this->send('GET', "/books/$id")['status']);
            } else {
                $edit = $this->send('POST', "/books/$id/edit", [], $this->cover());
                $this->assertSame(302, $edit['status'], $edit['body']);
                $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', (string) $this->storedObjectName($id));
            }

            $this->assertTrue(self::$bucket->object($other)->exists(), "The other object exists after: $action.");
        }
    }

    public function testEditWithoutChoosingAFileKeepsTheCover(): void
    {
        $id = $this->addBook(['title' => $this->uniqueTitle('Keep cover')], $this->cover());
        $objectName = $this->storedObjectName($id);

        $edit = $this->send('POST', "/books/$id/edit", ['title' => $this->uniqueTitle('Kept')], ['empty' => true]);
        $this->assertSame(302, $edit['status'], $edit['body']);

        $this->assertSame($objectName, $this->storedObjectName($id));
        $this->assertSame(200, $this->send('GET', "/books/$id/image")['status']);
    }

    public function testReplacingACoverDeletesTheOldOne(): void
    {
        $id = $this->addBook(['title' => $this->uniqueTitle('Replace cover')], $this->cover());
        $first = (string) $this->storedObjectName($id);

        $edit = $this->send('POST', "/books/$id/edit", [], $this->cover());
        $this->assertSame(302, $edit['status'], $edit['body']);

        $second = (string) $this->storedObjectName($id);
        $this->assertNotSame($first, $second);
        $this->assertTrue(self::$bucket->object($second)->exists());
        $this->assertFalse(self::$bucket->object($first)->exists());
    }

    public function testAddWithEmptyFileInput(): void
    {
        $id = $this->addBook(['title' => $this->uniqueTitle('Empty file input')], ['empty' => true]);
        $this->assertNull($this->storedObjectName($id));
        $this->assertSame(200, $this->send('GET', "/books/$id")['status']);
    }

    public function testRejectsAFileThatIsNotAnImage(): void
    {
        $title = $this->uniqueTitle('Not an image');
        $html = $this->tempFile('<html><body><script>alert(1)</script></body></html>');

        // The browser-supplied name and type claim that this is a PNG.
        $response = $this->send('POST', '/books/add', ['title' => $title], [
            'path' => $html,
            'name' => 'cover.png',
            'type' => 'image/png',
        ]);

        $this->assertSame(400, $response['status']);
        $this->assertFalse($this->listContains($title), 'No book is created.');
    }

    public function testRejectsAnOversizedImage(): void
    {
        $title = $this->uniqueTitle('Too large');
        $jpeg = file_get_contents($this->cover()['path']);
        $large = $this->tempFile($jpeg . str_repeat("\0", 2 * 1024 * 1024));

        $response = $this->send('POST', '/books/add', ['title' => $title], [
            'path' => $large,
            'name' => 'cover.jpg',
            'type' => 'image/jpeg',
        ]);

        $this->assertSame(400, $response['status']);
        $this->assertFalse($this->listContains($title), 'No book is created.');
    }

    public function testRejectsFieldsTheFormDoesNotHave(): void
    {
        // An object that no book owns. It must survive everything below.
        $victim = 'bookshelf-check-' . bin2hex(random_bytes(6)) . '.txt';
        self::$bucket->upload('not a cover', ['name' => $victim]);
        $this->objectNames[] = $victim;

        foreach (['image_object_name' => $victim, 'image_url' => "https://example.com/$victim", 'id' => 'x'] as $field => $value) {
            $title = $this->uniqueTitle('Extra field');
            $add = $this->send('POST', '/books/add', ['title' => $title, $field => $value]);
            $this->assertSame(400, $add['status'], "add with $field");
            $this->assertFalse($this->listContains($title), "No book is created with $field.");
        }

        $id = $this->addBook(['title' => $this->uniqueTitle('Extra field on edit')]);
        $edit = $this->send('POST', "/books/$id/edit", ['image_object_name' => $victim]);
        $this->assertSame(400, $edit['status']);
        $this->assertNull($this->storedObjectName($id));

        // A field sent as an array instead of text is rejected too.
        $this->assertSame(400, $this->send('POST', '/books/add', ['title' => ['a', 'b']])['status']);

        $this->assertSame(303, $this->send('POST', "/books/$id/delete")['status']);
        $this->assertTrue(self::$bucket->object($victim)->exists(), 'The unrelated object still exists.');
    }

    public function testEscapesStoredText(): void
    {
        $marker = bin2hex(random_bytes(6));
        $script = "<script>alert(\"$marker\")</script>";
        $breakout = "\"><img src=x onerror=alert('$marker')>";
        $id = $this->addBook([
            'title' => $script,
            'author' => $breakout,
            'published_date' => $breakout,
            'description' => "</textarea>$script",
        ]);

        foreach (["/books/$id", "/books/$id/edit"] as $path) {
            $body = $this->send('GET', $path)['body'];
            $this->assertStringNotContainsString($script, $body, $path);
            $this->assertStringNotContainsString($breakout, $body, $path);
            $this->assertStringContainsString(htmlspecialchars($script), $body, $path);
        }

        // Find the list page that shows this book, and check it the same way.
        $path = '/';
        for ($page = 0; $page < 200; $page++) {
            $body = $this->send('GET', $path)['body'];
            $this->assertStringNotContainsString($script, $body, $path);
            $this->assertStringNotContainsString($breakout, $body, $path);
            if (str_contains($body, "/books/$id\"")) {
                $this->assertStringContainsString(htmlspecialchars($script), $body, $path);
                return;
            }
            if (!preg_match('/href="\?page_token=([A-Za-z0-9]+)"/', $body, $match)) {
                break;
            }
            $path = '/?page_token=' . $match[1];
        }
        $this->fail('The book was not found in the list.');
    }

    /**
     * A cover just under the 2 MB limit is stored. Against a deployed copy,
     * this also shows that PHP's own upload limit is not lower than the app's.
     */
    public function testAcceptsACoverJustUnderTheLimit(): void
    {
        $jpeg = file_get_contents($this->cover()['path']);
        $contents = $jpeg . str_repeat("\0", 1900 * 1024 - strlen($jpeg));
        $path = $this->tempFile($contents);

        $id = $this->addBook(
            ['title' => $this->uniqueTitle('Large cover')],
            ['path' => $path, 'name' => 'cover.jpg', 'type' => 'image/jpeg']
        );

        $image = $this->send('GET', "/books/$id/image");
        $this->assertSame(200, $image['status']);
        $this->assertSame(md5($contents), md5($image['body']));
    }

    public function testRejectsAFieldThatIsTooLong(): void
    {
        $marker = bin2hex(random_bytes(6));

        // 200 bytes is the limit for a title.
        $this->addBook(['title' => str_pad($marker, 200, 'a')]);

        $tooLong = $this->send('POST', '/books/add', ['title' => str_pad("x$marker", 201, 'a')]);
        $this->assertSame(400, $tooLong['status']);
        $this->assertFalse($this->listContains("x$marker"), 'No book is created.');
    }

    /**
     * The list shows ten books on a page and links to the next page.
     */
    public function testListPagesThroughTheBooks(): void
    {
        $marker = bin2hex(random_bytes(6));
        for ($number = 1; $number <= 11; $number++) {
            $this->addBook(['title' => sprintf('Paging %s %02d', $marker, $number)]);
        }

        $found = 0;
        $pages = 0;
        $path = '/';
        while ($path !== null && $pages < 200) {
            $response = $this->send('GET', $path);
            $this->assertSame(200, $response['status'], "GET $path");
            $pages++;
            $onThisPage = substr_count($response['body'], "<h4>Paging $marker ");
            $this->assertLessThanOrEqual(10, $onThisPage);
            $found += $onThisPage;
            $path = preg_match('/href="\?page_token=([A-Za-z0-9]+)"/', $response['body'], $match)
                ? '/?page_token=' . $match[1]
                : null;
        }

        $this->assertSame(11, $found, 'Every book is listed exactly once.');
        $this->assertGreaterThanOrEqual(2, $pages);
    }

    /**
     * A form that a page on another website submits is refused. A browser
     * reports where the form came from in these headers.
     */
    public function testRefusesAFormSentFromAnotherSite(): void
    {
        $title = $this->uniqueTitle('Cross-site');
        $id = $this->addBook(['title' => $this->uniqueTitle('Target of a forged request')]);

        $fromAnotherSite = [
            ['Sec-Fetch-Site' => 'cross-site'],
            ['Sec-Fetch-Site' => 'same-site'],
            ['Sec-Fetch-Site' => 'cross-site', 'Origin' => $this->origin()],
            ['Origin' => 'https://attacker.example'],
            ['Origin' => 'null'],
        ];
        foreach ($fromAnotherSite as $headers) {
            $label = json_encode($headers);
            $add = $this->send('POST', '/books/add', ['title' => $title], null, $headers);
            $this->assertSame(403, $add['status'], "add with $label");
            $edit = $this->send('POST', "/books/$id/edit", ['title' => $title], null, $headers);
            $this->assertSame(403, $edit['status'], "edit with $label");
            $delete = $this->send('POST', "/books/$id/delete", null, null, $headers);
            $this->assertSame(403, $delete['status'], "delete with $label");
        }

        $this->assertFalse($this->listContains($title), 'No book is created or renamed.');
        $this->assertSame(200, $this->send('GET', "/books/$id")['status'], 'The book is not deleted.');

        // Reading a page from another site is allowed, for example by a link.
        $this->assertSame(200, $this->send('GET', '/', null, null, ['Sec-Fetch-Site' => 'cross-site'])['status']);
    }

    public function testAcceptsAFormSentFromTheAppsOwnPages(): void
    {
        $fromThisSite = [
            ['Sec-Fetch-Site' => 'same-origin'],
            ['Sec-Fetch-Site' => 'same-origin', 'Origin' => $this->origin()],
            ['Origin' => $this->origin()],
        ];
        foreach ($fromThisSite as $headers) {
            $id = $this->addBook(['title' => $this->uniqueTitle('Same site')], null, $headers);
            $delete = $this->send('POST', "/books/$id/delete", null, null, $headers);
            $this->assertSame(303, $delete['status'], json_encode($headers));
        }
    }

    public function testLogsRoute(): void
    {
        $response = $this->send('GET', '/logs');
        $this->assertSame(302, $response['status']);
        $this->assertSame('/', $response['location']);
    }

    public function testErrorsRoute(): void
    {
        $this->assertSame(500, $this->send('GET', '/errors')['status']);
    }
}
