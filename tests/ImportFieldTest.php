<?php

namespace SilverStripe\DocumentConverter\Tests;

use Page;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\Filesystem;
use SilverStripe\Assets\Image;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Session;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\DocumentConverter\ImportField;
use SilverStripe\DocumentConverter\Tests\Stubs\MockDocvertService;
use SilverStripe\DocumentConverter\Tests\Stubs\TestPage;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Versioned\Versioned;

class ImportFieldTest extends SapphireTest
{
    protected static $extra_dataobjects = [
        TestPage::class,
    ];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('ImportFieldTest');
        Versioned::set_stage(Versioned::DRAFT);
        $this->logInWithPermission('ADMIN');
        $this->dir = TEMP_PATH . '/' . uniqid('ImportFieldTest');
        Filesystem::makeFolder($this->dir . '/output');
        MockDocvertService::$dir = $this->dir . '/output';
        ImportField::config()->set('importer_class', MockDocvertService::class);
        MockDocvertService::$result = '<p>Intro</p><h1>One</h1><p style="color: red">First</p>'
            . "<h1>What's new</h1><p>Second</p>";
    }

    protected function tearDown(): void
    {
        Filesystem::removeFolder($this->dir);
        MockDocvertService::$dir = null;
        TestAssetStore::reset();
        parent::tearDown();
    }

    public function testImport()
    {
        $page = $this->createPage();
        $response = $this->import($page);

        $this->assertSame(200, $response->getStatusCode());
        // UploadField treats the presence of an "error" key as a failed upload
        $this->assertArrayNotHasKey('error', json_decode($response->getBody(), true)[0]);
        $content = $this->reload($page)->Content;
        $this->assertStringContainsString('First', $content);
        $this->assertStringNotContainsString('style=', $content);
        $this->assertStringNotContainsString('pre-import', $content);
        $this->assertFalse($this->reload($page)->isPublished());
    }

    public function testConversionErrorIsReported()
    {
        MockDocvertService::$result = ['error' => 'It broke'];
        $page = $this->createPage();
        $child = $this->createChild($page, 'Old');
        $response = $this->import($page);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['message' => ['type' => 'error', 'value' => 'It broke']],
            json_decode($response->getBody(), true)
        );
        $this->assertStringContainsString('pre-import', $this->reload($page)->Content);
        $this->assertNotNull(Page::get()->byID($child->ID));
    }

    public function testSplitImportReplacesChildren()
    {
        $page = $this->createPage();
        $draft = $this->createChild($page, 'Old draft');
        $published = $this->createChild($page, 'Old published');
        $published->publishSingle();
        $reused = $this->createChild($page, "What's new");

        $this->import($page, ['SplitHeader' => 1, 'PublishPages' => 1]);

        $children = $this->reload($page)->Children();
        $this->assertSame(['One', "What's new"], $children->sort('Title')->column('Title'));
        $this->assertSame($reused->ID, $children->find('Title', "What's new")->ID);
        $this->assertStringContainsString('Second', $children->find('ID', $reused->ID)->Content);
        $this->assertTrue($children->first()->isPublished());
        foreach ([$draft, $published] as $old) {
            foreach ([Versioned::DRAFT, Versioned::LIVE] as $stage) {
                $this->assertNull(Versioned::get_by_stage(Page::class, $stage)->byID($old->ID));
            }
        }
    }

    public function testTableOfContents()
    {
        $page = $this->createPage();
        $this->import($page, ['IncludeTOC' => 1]);
        $this->assertStringContainsString('<a href="#h1.1">One</a>', $this->reload($page)->Content);
    }

    public function testImagesAreImported()
    {
        $name = uniqid('documentconverter') . '.png';
        $this->createImageFile($this->dir . '/output/' . $name);
        MockDocvertService::$result = '<p>Hi <img src="' . $name . '" alt="My &quot;pic&quot;" />'
            . '<img src="' . $name . '" /></p>';
        $page = $this->createPage();
        $this->import($page);

        // The same image being used twice should only be stored once
        $this->assertCount(1, Image::get()->filter('Name:StartsWith', basename($name, '.png')));
        $image = Image::get()->find('Name', $name);
        $this->assertTrue($image->exists());
        $this->assertDirectoryDoesNotExist($this->dir . '/output');
        $content = $this->reload($page)->Content;
        $this->assertStringContainsString('[image src="' . $image->getURL() . '" id="' . $image->ID . '"', $content);
        $this->assertStringContainsString('alt="My pic"]', $content);
        $this->assertStringNotContainsString('<img', $content);
    }

    public function testImagesOutsideOfOutputDirAreIgnored()
    {
        $name = uniqid('documentconverter') . '.png';
        $this->createImageFile($this->dir . '/' . $name);
        MockDocvertService::$result = '<p>Hi <img src="../' . $name . '" /></p>';
        $this->import($this->createPage());

        $this->assertNull(Image::get()->find('Name', $name));
    }

    private function createImageFile(string $path): void
    {
        $image = imagecreatetruecolor(2, 2);
        imagepng($image, $path);
    }

    private function createPage(): TestPage
    {
        $page = TestPage::create(['Title' => 'Parent']);
        $page->write();
        return $page;
    }

    private function createChild(Page $parent, string $title): Page
    {
        $page = Page::create(['Title' => $title, 'ParentID' => $parent->ID]);
        $page->write();
        return $page;
    }

    private function reload(Page $page): Page
    {
        return Page::get()->byID($page->ID);
    }

    private function import(Page $page, array $options = []): HTTPResponse
    {
        $field = ImportField::create('ImportedFromFile');
        $form = Form::create(Controller::create(), 'Form', FieldList::create($field), FieldList::create());
        $form->loadDataFrom($page);
        $form->disableSecurityToken();
        $request = new HTTPRequest('POST', '/', [], $options + ['Upload' => [
            'name' => 'test.docx',
            'size' => 4,
            'type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'error' => UPLOAD_ERR_OK,
            'tmp_name' => '/not/used',
        ]]);
        $request->setSession(new Session([]));
        return $field->upload($request);
    }
}
