<?php
#
# Copyright 2019 Google LLC.
#
# Licensed under the Apache License, Version 2.0 (the "License");
# you may not use this file except in compliance with the License.
# You may obtain a copy of the License at
#
#     http://www.apache.org/licenses/LICENSE-2.0
#
# Unless required by applicable law or agreed to in writing, software
# distributed under the License is distributed on an "AS IS" BASIS,
# WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
# See the License for the specific language governing permissions and
# limitations under the License.

declare(strict_types=1);

/**
 * The page for one book.
 *
 * @var array{book: \Google\Cloud\Samples\Bookshelf\Book} $data
 */
$book = $data['book'];
?>

<h3>Book</h3>
<form method="post" action="/books/<?= htmlspecialchars($book->id) ?>/delete" id="deleteForm">
  <div class="btn-group">
    <a href="/books/<?= htmlspecialchars($book->id) ?>/edit" class="btn btn-primary btn-sm">
      <i class="glyphicon glyphicon-edit"></i>
      Edit book
    </a>
    <button id="submit" type="submit" class="btn btn-danger btn-sm">
      <i class="glyphicon glyphicon-trash"></i>
      Delete book
    </button>
  </div>
</form>

<div class="media">
  <?php if ($book->coverObjectName !== null): ?>
  <div class="media-left">
    <img class="book-image" src="/books/<?= htmlspecialchars($book->id) ?>/image" />
  </div>
  <?php endif ?>
  <div class="media-body">
    <h4 class="book-title">
      <?= htmlspecialchars($book->title) ?>
      <small><?= htmlspecialchars($book->publishedDate) ?></small>
    </h4>
    <h5 class="book-author">By <?= htmlspecialchars($book->author ?: 'Unknown') ?></h5>
    <p class="book-description"><?= htmlspecialchars($book->description) ?></p>
  </div>
</div>
