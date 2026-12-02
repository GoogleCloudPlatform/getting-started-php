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

/**
 * A list view of a set of books.
 *
 * @param array       $books         The books to display.
 * @param string|null $nextPageToken The ID to continue from, if there might be
 *                                   more books.
 */
?>

<h3>Books</h3>
<a href="/books/add" class="btn btn-success btn-sm">
  <i class="glyphicon glyphicon-plus"></i>
  Add book
</a>

<?php foreach ($books as $book): ?>
<div class="media">
  <a href="/books/<?= htmlspecialchars($book['id']) ?>">
    <?php if (!empty($book['image_object_name'])): ?>
      <div class="media-left">
        <img src="/books/<?= htmlspecialchars($book['id']) ?>/image">
      </div>
    <?php endif ?>
    <div class="media-body">
      <h4><?= htmlspecialchars($book['title'] ?? '') ?></h4>
      <p><?= htmlspecialchars($book['author'] ?? '') ?></p>
    </div>
  </a>
</div>
<?php endforeach ?>
<?php if (!$books): ?>
<p>No books found</p>
<?php elseif ($nextPageToken): ?>
<nav>
  <ul class="pager">
    <li><a href="?page_token=<?= htmlspecialchars(rawurlencode($nextPageToken)) ?>">More</a></li>
  </ul>
</nav>
<?php endif ?>
