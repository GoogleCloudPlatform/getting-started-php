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
use Throwable;

/**
 * Renders the plain PHP templates in a directory.
 *
 * A template reads its values from the $data array and must escape every
 * value it prints.
 */
final readonly class View
{
    public function __construct(private string $directory)
    {
    }

    /**
     * Writes a template, inside the base layout, to the response.
     *
     * @param array<string, mixed> $data Values for the template.
     */
    public function render(Response $response, string $template, array $data = []): Response
    {
        $content = $this->renderFile($template, $data);
        $response->getBody()->write($this->renderFile('base', ['content' => $content]));
        return $response;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderFile(string $template, array $data): string
    {
        // Run the template in a function of its own, so that it can read
        // $data and nothing else.
        $include = static function (string $templateFile, array $data): void {
            require $templateFile;
        };

        ob_start();
        try {
            $include($this->directory . '/' . $template . '.php', $data);
            return (string) ob_get_clean();
        } catch (Throwable $e) {
            // Discard the partly rendered page so it is not sent with the error.
            ob_end_clean();
            throw $e;
        }
    }
}
