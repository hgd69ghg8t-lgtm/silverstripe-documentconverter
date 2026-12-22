<?php

namespace SilverStripe\DocumentConverter\Tests\Stubs;

use SilverStripe\Dev\TestOnly;
use SilverStripe\DocumentConverter\ServiceConnector;
use ZipArchive;

/**
 * Responds as a conversion service would, without making a request.
 */
class TestServiceConnector extends ServiceConnector implements TestOnly
{
    public int $status = 200;

    /**
     * Files to put in the zip which is returned, as name => content.
     */
    public array $files = [];

    public int $requests = 0;

    public array $messages = [];

    protected function sendRequest(string $outputPath): int
    {
        $this->requests++;
        // An empty response is left as it is, since a zip without any files can't be created
        if ($this->status === 200 && $this->files) {
            $zip = new ZipArchive();
            $zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            foreach ($this->files as $name => $content) {
                $zip->addFromString($name, $content);
            }
            $zip->close();
        }
        return $this->status;
    }

    protected function log(string $message): void
    {
        $this->messages[] = $message;
    }
}
