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

use Google\Cloud\Logging\LoggingClient;

require_once __DIR__ . '/../BookshelfChecks.php';

/**
 * Runs the Bookshelf checks against a deployed copy of the app, and checks
 * that its log entries reach Cloud Logging.
 *
 * Environment variables:
 *   BOOKSHELF_URL         The service URL, for example the one printed by
 *                         `gcloud run deploy`. Required.
 *   BOOKSHELF_ID_TOKEN    An identity token, if the service requires
 *                         authentication: `gcloud auth print-identity-token`.
 *   BOOKSHELF_SERVICE     The Cloud Run service name. Defaults to "bookshelf".
 *   FIRESTORE_COLLECTION  The collection the service uses. Defaults to "books".
 *   FIRESTORE_DATABASE    The database the service uses. Defaults to
 *                         "(default)".
 */
class DeployedTest extends BookshelfChecks
{
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('BOOKSHELF_URL');
        if (!$url) {
            self::fail('Set the BOOKSHELF_URL environment variable to the URL of the deployed service.');
        }
        self::$baseUrl = rtrim($url, '/');
        self::connect(getenv('FIRESTORE_COLLECTION') ?: 'books');
    }

    protected function origin(): string
    {
        return self::$baseUrl;
    }

    protected function send(
        string $method,
        string $path,
        ?array $form = null,
        ?array $file = null,
        array $extraHeaders = []
    ): array {
        $headers = [];
        if ($token = getenv('BOOKSHELF_ID_TOKEN')) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        foreach ($extraHeaders as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }

        $body = null;
        if ($file !== null) {
            // A multipart form, as a browser sends when the form has a file input.
            $boundary = 'bookshelf-' . bin2hex(random_bytes(8));
            $body = '';
            foreach ($form ?? [] as $name => $value) {
                $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
            }
            $empty = isset($file['empty']);
            $body .= sprintf(
                "--%s\r\nContent-Disposition: form-data; name=\"image\"; filename=\"%s\"\r\nContent-Type: %s\r\n\r\n%s\r\n--%s--\r\n",
                $boundary,
                $empty ? '' : $file['name'],
                $empty ? 'application/octet-stream' : $file['type'],
                $empty ? '' : file_get_contents($file['path']),
                $boundary
            );
            $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
        } elseif ($method === 'POST') {
            $body = http_build_query($form ?? []);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }

        if ($body !== null) {
            // PHP leaves this header out when the body is empty, and Cloud Run
            // rejects a POST without it.
            $headers[] = 'Content-Length: ' . strlen($body);
        }

        $stream = fopen(self::$baseUrl . $path, 'r', false, stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body,
            // Return error responses and redirects to the test as they are.
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 120,
        ]]));
        if ($stream === false) {
            $this->fail("$method $path failed.");
        }
        $responseHeaders = stream_get_meta_data($stream)['wrapper_data'];
        $responseBody = stream_get_contents($stream);
        fclose($stream);

        preg_match('#^HTTP/\S+ (\d{3})#', $responseHeaders[0], $status);
        $header = function (string $name) use ($responseHeaders): ?string {
            foreach ($responseHeaders as $line) {
                if (stripos($line, $name . ':') === 0) {
                    return trim(substr($line, strlen($name) + 1));
                }
            }
            return null;
        };

        return [
            'status' => (int) $status[1],
            'location' => $header('Location'),
            'contentType' => (string) $header('Content-Type'),
            'body' => (string) $responseBody,
        ];
    }

    /**
     * Returns the text of the first matching log entry written by the service
     * after $since, waiting up to two minutes for it to arrive.
     */
    private function waitForLogEntry(string $filter, string $since): ?string
    {
        $logging = new LoggingClient(['projectId' => (string) getenv('GOOGLE_CLOUD_PROJECT')]);
        $filter = sprintf(
            'resource.type="cloud_run_revision" AND resource.labels.service_name="%s" AND timestamp>="%s" AND %s',
            getenv('BOOKSHELF_SERVICE') ?: 'bookshelf',
            $since,
            $filter
        );
        for ($attempt = 0; $attempt < 24; $attempt++) {
            foreach ($logging->entries(['filter' => $filter, 'pageSize' => 1]) as $entry) {
                $info = $entry->info();
                return $info['textPayload'] ?? json_encode($info['jsonPayload'] ?? []);
            }
            sleep(5);
        }
        return null;
    }

    public function testLogEntryReachesCloudLogging(): void
    {
        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 5);
        $this->assertSame(302, $this->send('GET', '/logs')['status']);

        $entry = $this->waitForLogEntry(
            'severity=NOTICE AND "Hey, you triggered a custom log entry. Good job!"',
            $since
        );
        $this->assertNotNull($entry, 'A NOTICE entry with the message was not found in Cloud Logging.');
    }

    public function testErrorIsLoggedForErrorReporting(): void
    {
        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 5);
        $this->assertSame(500, $this->send('GET', '/errors')['status']);

        $entry = $this->waitForLogEntry(
            'severity=ERROR AND jsonPayload.message:"This is an intentional exception."',
            $since
        );
        $this->assertNotNull($entry, 'An ERROR entry for the exception was not found in Cloud Logging.');
        $this->assertStringContainsString('ReportedErrorEvent', $entry);
        $this->assertStringContainsString('Stack trace', $entry);
    }
}
