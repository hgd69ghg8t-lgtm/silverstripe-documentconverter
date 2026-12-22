<?php

namespace SilverStripe\DocumentConverter\Tests\Stubs;

use SilverStripe\Dev\TestOnly;
use SilverStripe\DocumentConverter\ServiceConnector;

class MockDocvertService extends ServiceConnector implements TestOnly
{
    public static string|array $result = '<h1>Fake document</h1><p>For testing purposes.</p>';

    public static ?string $dir = null;

    /**
     * Paths of the files which have been passed to the service.
     */
    public static array $imported = [];

    public function import()
    {
        self::$imported[] = $this->fileDescriptor['path'];
        $this->outputDir = self::$dir;
        return self::$result;
    }
}
