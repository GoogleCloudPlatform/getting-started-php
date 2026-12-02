# Getting started with PHP on Google Cloud

This directory contains the Bookshelf app used in the
[Get started with PHP][getting-started] tutorial. Follow the tutorial to deploy
and use the app.

The app is a [Slim][slim] app that stores books in Firestore and cover images
in Cloud Storage.

Note: Bookshelf is a demo app, not a production app. It has no sign-in, so
anyone who can reach the app can add, change, and delete books. Deploy it so
that only you can reach it. A production app also needs user accounts,
permissions, and limits on how much each user can upload.

## Requirements

*   PHP 8.3 or later with the [gRPC extension][grpc].
*   [Composer][composer].
*   A Google Cloud project with a Firestore database in Native mode and a
    Cloud Storage bucket named `PROJECT_ID_bucket`.

## Run the app locally

```sh
composer install
GOOGLE_CLOUD_PROJECT=PROJECT_ID php -S localhost:8080
```

Replace `PROJECT_ID` with your Google Cloud project ID.

The app reads these environment variables:

| Variable | Purpose | Default |
|---|---|---|
| `GOOGLE_CLOUD_PROJECT` | The project ID. Required. | |
| `FIRESTORE_DATABASE` | The Firestore database. | `(default)` |
| `FIRESTORE_COLLECTION` | The collection that holds the books. | `books` |
| `APP_DEBUG` | Set to `true` to show error details in the browser. | off |

## How the code is organized

*   `index.php` and `app.php` create the Slim app and its middleware.
*   `routes/web.php` creates the Firestore and Cloud Storage clients and maps
    each URL to a method of `BookController`.
*   `src/` contains the classes: `BookController` handles requests,
    `BookRepository` reads and writes Firestore, and `CoverStore` reads and
    writes Cloud Storage.
*   `resources/views/` contains the page templates.

## Cover images

The app stores each cover image in the bucket and sends it to the browser from
the `/books/BOOK_ID/image` route. The bucket and its objects stay private.

Uploads are limited to JPEG, PNG, GIF, and WebP images of up to 2 MB.

## Forms from other websites

The app refuses a form that a page on another website submits from a visitor's
browser, which is known as cross-site request forgery. `CrossSiteRequestGuard`
checks the `Sec-Fetch-Site` and `Origin` headers that browsers send.

## Run the tests

The tests read and write the Firestore database and the bucket in your project.

```sh
composer install
GOOGLE_CLOUD_PROJECT=PROJECT_ID vendor/bin/phpunit -c phpunit.xml.dist
```

To run the same checks against a deployed copy of the app:

```sh
GOOGLE_CLOUD_PROJECT=PROJECT_ID \
BOOKSHELF_URL=SERVICE_URL \
BOOKSHELF_ID_TOKEN=$(gcloud auth print-identity-token) \
vendor/bin/phpunit -c phpunit.xml.dist --testsuite deployed
```

Replace `SERVICE_URL` with the URL of the Cloud Run service. Omit
`BOOKSHELF_ID_TOKEN` if the service allows unauthenticated requests.

[getting-started]: https://cloud.google.com/php/getting-started
[slim]: https://www.slimframework.com/
[grpc]: https://cloud.google.com/php/docs/reference/help/grpc
[composer]: https://getcomposer.org/
