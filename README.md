# Silverstripe Document Converter

[![CI](https://github.com/silverstripe/silverstripe-documentconverter/actions/workflows/ci.yml/badge.svg)](https://github.com/silverstripe/silverstripe-documentconverter/actions/workflows/ci.yml)
[![Silverstripe supported module](https://img.shields.io/badge/silverstripe-supported-0071C4.svg)](https://www.silverstripe.org/software/addons/silverstripe-commercially-supported-module-list/)

## Overview

The module adds functionality to import OpenOffice-compatible files (doc, docx, etc) into Silverstripe pages and content.

## Installation

To install the CMS 6 version from this fork:

```sh
composer config repositories.documentconverter vcs https://github.com/hgd69ghg8t-lgtm/silverstripe-documentconverter
composer require silverstripe/documentconverter:4.x-dev
```

The `curl`, `tidy` and `zip` PHP extensions are required.

Add the "Import" tab to pages by creating `app/_config/documentconverter.yml`:

```yml
---
Name: app-documentconverter
---
Page:
  extensions:
    - SilverStripe\DocumentConverter\PageExtension
```

Then rebuild the database:

```sh
vendor/bin/sake db:build --flush
```

## Configuration

You will need to set the following three environment variables:
- `DOCVERT_USERNAME`
- `DOCVERT_PASSWORD`
- `DOCVERT_URL`

**Note:** This module was primarily designed for Common Web Platform (CWP) clients, where the conversion service is provided. If you're not using CWP, you need to run your own conversion service.

### Using the module without CWP

Documents are sent to `DOCVERT_URL` as a `POST` request, in a form field called `file`. The service must respond with a 200 status and a zip file, which has the converted document as `index.html` in its top level directory. Image paths must be relative to that file.

The converter below does this using [Pandoc](https://pandoc.org). It's intended for local testing only: it ignores the username and password, so don't make it publicly accessible.

1. Install Pandoc, e.g. `sudo apt-get install pandoc` or `brew install pandoc`.
2. Save this as `converter.php` in its own directory, outside of your website:

    ```php
    <?php
    // Converts an uploaded .docx to a zip containing index.html and its images
    $upload = $_FILES['file'] ?? null;
    if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        exit('No file uploaded');
    }

    $dir = sys_get_temp_dir() . '/' . uniqid('convert', true);
    mkdir($dir);
    exec(sprintf(
        'cd %s && pandoc --from=docx --to=html --extract-media=. --output=index.html %s 2>&1',
        escapeshellarg($dir),
        escapeshellarg($upload['tmp_name'])
    ), $output, $exitCode);

    if ($exitCode === 0) {
        $zipPath = $dir . '.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $zip->addFile($file->getPathname(), substr($file->getPathname(), strlen($dir) + 1));
        }
        $zip->close();
        header('Content-Type: application/zip');
        readfile($zipPath);
        unlink($zipPath);
    } else {
        http_response_code(500);
        error_log(implode("\n", $output));
    }
    exec('rm -rf ' . escapeshellarg($dir));
    ```

3. Start the converter from that directory, and leave it running while you import documents:

    ```sh
    php -d upload_max_filesize=50M -d post_max_size=50M -S 127.0.0.1:8090 converter.php
    ```

4. Add these to your website's `.env` file:

    ```sh
    DOCVERT_URL="http://127.0.0.1:8090/"
    DOCVERT_USERNAME="local"
    DOCVERT_PASSWORD="local"
    ```

Things to be aware of:
- Only `.docx` files are supported. Save older `.doc` files as `.docx` first.
- Splitting a document into pages relies on Word's "Heading 1" and "Heading 2" styles.
- If your website runs in a container, run the converter in the same container, as `127.0.0.1` refers to the container itself.
- Your website's own PHP upload limits also apply.

### Using a custom importer

Documents are converted by `SilverStripe\DocumentConverter\ServiceConnector`. You can use a different class by setting the `importer_class` configuration:

```yml
SilverStripe\DocumentConverter\ImportField:
  importer_class: App\MyImporter
```

If your class doesn't extend `ServiceConnector` it must implement these methods:
- `import()`: returns the converted HTML, or an array with an `error` key.
- `getOutputDir()`: returns the directory which image paths in the HTML are relative to, or `null` if there are no images.
- `cleanup()`: removes any temporary files. Called once the import has been processed.

## User Guide

For usage instructions see the [User guide](docs/en/userguide/index.md).

### Translations

Translations of the natural language strings are managed through a third party translation interface, transifex.com. Newly added strings will be periodically uploaded there for translation, and any new translations will be merged back to the project source code.

Please use [https://www.transifex.com/projects/p/silverstripe-documentconverter](https://www.transifex.com/projects/p/silverstripe-documentconverter) to contribute translations, rather than sending pull requests with YAML files.
