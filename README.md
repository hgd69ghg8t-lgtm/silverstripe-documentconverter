# Silverstripe Document Converter (CMS 6 fork)

Imports Word documents into Silverstripe CMS pages, including headings, tables and images.

> [!NOTE]
> This is an independently updated fork of [silverstripe/silverstripe-documentconverter](https://github.com/silverstripe/silverstripe-documentconverter). It is **not maintained, supported or endorsed by Silverstripe**. Please don't report problems with this version to Silverstripe.

## What's changed

- Supports Silverstripe CMS 6 and PHP 8.3+. CMS 5 is no longer supported.
- Import options, upload errors, image imports and replacing old subpages now work correctly.
- Only real uploads of `.doc` and `.docx` files are sent to the conversion service.
- Table of contents links, and the link to the kept document, keep working once the pages are published.
- Another document can be imported into a page after keeping the original of an earlier one.
- You're asked to confirm an import before it starts, and told what it will replace.
- Only the original of the latest import is kept, instead of a copy for every import.

## What you need

- Silverstripe CMS 6 and PHP 8.3 or later, with the `curl`, `tidy` and `zip` extensions.
- **A document conversion service.** The module doesn't convert documents itself. There's a [small converter](#conversion-service) below for local testing.
- Optional: `silverstripe/htmleditor-tinymce`, if page content shows as plain text instead of a rich text editor.

## Installation

```sh
composer config repositories.documentconverter vcs https://github.com/hgd69ghg8t-lgtm/silverstripe-documentconverter
composer require silverstripe/documentconverter:4.x-dev
```

Add the "Import" tab to pages in `app/_config/documentconverter.yml`:

```yml
---
Name: app-documentconverter
---
Page:
  extensions:
    - SilverStripe\DocumentConverter\PageExtension
```

Add your conversion service to `.env`. These values are for the converter below:

```sh
DOCVERT_URL="http://127.0.0.1:8090/"
DOCVERT_USERNAME="local"
DOCVERT_PASSWORD="local"
```

Then rebuild the database:

```sh
vendor/bin/sake db:build --flush
```

See the [user guide](docs/en/userguide/index.md) for how to import a document. **Importing replaces the page's content and archives its existing subpages.**

## Conversion service

The module sends each document as a `POST` request, in a form field called `file`. The service must return a 200 status and a zip with `index.html` at the top level, plus any images it refers to.

For local testing you can use this converter, which needs [Pandoc](https://pandoc.org/installing.html). It only supports `.docx` files and has no password check, so don't make it publicly accessible.

<details>
<summary>converter.php</summary>

Save this in its own directory, outside of your website:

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

</details>

Start it from that directory, and leave it running while you import documents:

```sh
php -d upload_max_filesize=50M -d post_max_size=50M -S 127.0.0.1:8090 converter.php
```

If an import fails, the CMS only shows a general message. The cause (e.g. the response status of the service) is logged as a warning, so check your site's error log.

## Configuration

Only `.doc` and `.docx` files can be imported. If your conversion service supports other formats, allow them in your YAML config. The format also has to be in `SilverStripe\Assets\File.allowed_extensions` for "Keep the original document" to work.

```yml
SilverStripe\DocumentConverter\ImportField:
  allowed_extensions:
    rtf: true
```

Authors are asked to confirm each import before it starts. To turn that off:

```yml
SilverStripe\DocumentConverter\ImportField:
  confirm_import: false
```

Imported content is limited to the elements and attributes your HTML editor allows. If there's no editor module installed, `fallback_valid_elements` on `SilverStripe\DocumentConverter\ImportField` is used instead.

To connect to a different kind of service, set `importer_class` on `SilverStripe\DocumentConverter\ImportField` to your own subclass of `SilverStripe\DocumentConverter\ServiceConnector`, and override `import()`.

## Credits and licence

Originally created by [Silverstripe Ltd](https://www.silverstripe.org) and its [contributors](https://github.com/silverstripe/silverstripe-documentconverter/graphs/contributors). Thank you for the work this fork is built on.

Released under the [BSD 3-Clause licence](LICENSE)
