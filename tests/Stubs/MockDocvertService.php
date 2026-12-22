<?php

namespace SilverStripe\DocumentConverter\Tests\Stubs;

use SilverStripe\Dev\TestOnly;
use SilverStripe\DocumentConverter\ServiceConnector;

class MockDocvertService extends ServiceConnector implements TestOnly
{
    public static string|array $result = '<h1>Fake document</h1><p>For testing purposes.</p>';

    public static ?string $dir = null;

    public function import()
    {
        $this->outputDir = self::$dir;
        return self::$result;
    }
}
