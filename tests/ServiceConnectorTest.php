<?php

namespace SilverStripe\DocumentConverter\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\DocumentConverter\ServiceConnector;
use SilverStripe\DocumentConverter\Tests\Stubs\TestServiceConnector;

class ServiceConnectorTest extends SapphireTest
{
    private const UNREACHABLE = 'Could not contact document conversion server';

    private const FAILED = 'Could not process document';

    private ?TestServiceConnector $connector = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connector = new TestServiceConnector(['name' => 'test.docx', 'path' => '/not/used', 'mimeType' => '']);
        $this->connector->setUrl('http://localhost/convert');
    }

    protected function tearDown(): void
    {
        $this->connector->cleanup();
        parent::tearDown();
    }

    public function testImportReturnsConvertedDocument()
    {
        $this->connector->files = ['index.html' => '<p>Converted</p>', 'media/image.png' => 'image'];

        $this->assertSame('<p>Converted</p>', $this->connector->import());
        $dir = $this->connector->getOutputDir();
        $this->assertStringStartsWith(TEMP_PATH, $dir);
        $this->assertFileExists($dir . '/media/image.png');

        $this->connector->cleanup();
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertNull($this->connector->getOutputDir());
    }

    public function testFilesAreNotExtractedOutsideOfOutputDir()
    {
        $name = uniqid('documentconverter') . '.txt';
        $this->connector->files = ['index.html' => '<p>Converted</p>', '../' . $name => 'escaped'];
        $this->connector->import();

        $this->assertFileDoesNotExist(dirname($this->connector->getOutputDir()) . '/' . $name);
    }

    public static function provideErrors(): array
    {
        return [
            'no response' => [0, [], ServiceConnectorTest::UNREACHABLE],
            'wrong credentials' => [401, [], ServiceConnectorTest::UNREACHABLE],
            'wrong URL' => [404, [], ServiceConnectorTest::UNREACHABLE],
            'service is down' => [503, [], ServiceConnectorTest::UNREACHABLE],
            'document was rejected' => [400, [], ServiceConnectorTest::FAILED],
            'conversion failed' => [500, [], ServiceConnectorTest::FAILED],
            'nothing was converted' => [200, [], ServiceConnectorTest::FAILED],
            'no index.html' => [200, ['document.html' => '<p>Converted</p>'], ServiceConnectorTest::FAILED],
        ];
    }

    #[DataProvider('provideErrors')]
    public function testErrors(int $status, array $files, string $expected)
    {
        $this->connector->status = $status;
        $this->connector->files = $files;
        $result = $this->connector->import();

        $this->assertIsArray($result);
        $this->assertStringContainsString($expected, $result['error']);
    }

    public function testMissingUrlIsReported()
    {
        Environment::setEnv('DOCVERT_URL', '');
        ServiceConnector::config()->set('url', null);
        $this->connector->setUrl(null);
        $result = $this->connector->import();

        $this->assertStringContainsString(ServiceConnectorTest::UNREACHABLE, $result['error']);
        $this->assertSame(0, $this->connector->requests);
        $this->assertStringContainsString('DOCVERT_URL', $this->connector->messages[0]);
    }

    public function testDetailsCanComeFromConfigOrEnvironment()
    {
        $connector = new ServiceConnector([]);
        Environment::setEnv('DOCVERT_USERNAME', 'env-user');
        $this->assertSame('env-user', $connector->getUsername());

        ServiceConnector::config()->set('username', 'config-user');
        $this->assertSame('config-user', $connector->getUsername());

        $connector->setUsername('instance-user');
        $this->assertSame('instance-user', $connector->getUsername());
    }
}
