<?php

namespace SilverStripe\DocumentConverter\Tests;

use Page;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testRepeatedHeadingsCreateSeparatePages()
    {
        MockDocvertService::$result = '<h1>Summary</h1><p>First</p><h1>Summary</h1><p>Second</p>';
        $page = $this->createPage();
        // Importing again should reuse the pages rather than adding more
        foreach ([1, 2] as $ignored) {
            $this->import($page, ['SplitHeader' => 1]);
            $children = $this->reload($page)->Children()->sort('Sort')->toArray();
            $this->assertCount(2, $children);
            $this->assertStringContainsString('First', $children[0]->Content);
            $this->assertStringContainsString('Second', $children[1]->Content);
        }
    }

    public function testSplitImportOrdersReusedChildren()
    {
        MockDocvertService::$result = '<p>Intro</p><h1>A</h1><p>a</p><h1>B</h1><p>b</p><h1>C</h1><p>c</p>';
        $page = $this->createPage();
        $this->createChild($page, 'C');
        $this->import($page, ['SplitHeader' => 1]);

        $this->assertSame(['A', 'B', 'C'], $this->reload($page)->Children()->sort('Sort')->column('Title'));
    }

    public function testSplitImportWithoutIntroductionClearsContent()
    {
        MockDocvertService::$result = '<h1>One</h1><p>First</p>';
        $page = $this->createPage();
        $this->import($page, ['SplitHeader' => 1]);

        $this->assertSame('', trim($this->reload($page)->Content ?? ''));
    }

    public function testHeadingTitles()
    {
        $long = trim(str_repeat('Māori heading ', 30));
        MockDocvertService::$result = '<p>Intro</p><h1>Part one<br />Beginning</h1><p>First</p>'
            . '<h1>' . $long . '</h1><p>Second</p>'
            . '<h1><img src="https://example.com/a.png" alt="" /></h1><p>Third</p>';
        $page = $this->createPage();
        $response = $this->import($page, ['SplitHeader' => 1]);

        $this->assertSame(200, $response->getStatusCode());
        $children = $this->reload($page)->Children()->sort('Sort')->toArray();
        $this->assertCount(2, $children);
        $this->assertSame('Part one Beginning', $children[0]->Title);
        $this->assertSame(mb_substr($long, 0, 255), $children[1]->Title);
        // A heading without any text can't be used as a title, so it stays in the current section
        $this->assertStringContainsString('Third', $children[1]->Content);
        $this->assertStringContainsString('Intro', $this->reload($page)->Content);
    }

    public function testImagesInHeadings()
    {
        $name = uniqid('documentconverter') . '.png';
        $this->createImageFile($this->dir . '/output/' . $name);
        $img = '<img src="' . $name . '" />';
        MockDocvertService::$result = "<p>Intro</p><h1>$img</h1><h1>$img Title</h1><p>First</p>";
        $page = $this->createPage();
        $this->import($page, ['SplitHeader' => 1]);

        $this->assertSame(['Title'], $this->reload($page)->Children()->column('Title'));
        $this->assertStringContainsString('[image', $this->reload($page)->Content);
    }

    public function testLineBreaksAreKept()
    {
        MockDocvertService::$result = '<p>12 High Street<br />Wellington</p><p><br /></p>';
        $page = $this->createPage();
        $this->import($page);

        $this->assertMatchesRegularExpression(
            '#^<p>12 High Street<br ?/?>\s*Wellington</p>$#',
            trim($this->reload($page)->Content)
        );
    }

    public static function provideEmptyDocument(): array
    {
        return [
            'nothing' => [''],
            'only empty elements' => ['<p></p><h1></h1>'],
        ];
    }

    #[DataProvider('provideEmptyDocument')]
    public function testEmptyDocumentIsReported(string $html)
    {
        MockDocvertService::$result = $html;
        $page = $this->createPage();
        $child = $this->createChild($page, 'Old');
        $response = $this->import($page, ['SplitHeader' => 1, 'IncludeTOC' => 1]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('error', json_decode($response->getBody(), true)['message']['type']);
        $this->assertStringContainsString('pre-import', $this->reload($page)->Content);
        $this->assertNotNull(Page::get()->byID($child->ID));
        $this->assertDirectoryDoesNotExist($this->dir . '/output');
    }

    public function testTableOfContentsKeepsSpecialCharacters()
    {
        MockDocvertService::$result = '<h1>Café &amp; “bar”</h1><p>Māori</p>';
        $page = $this->createPage();
        $this->import($page, ['IncludeTOC' => 1]);

        $content = $this->reload($page)->Content;
        $this->assertStringContainsString('<a href="#h1.1">Café &amp; “bar”</a>', $content);
        $this->assertStringContainsString('Māori', $content);
    }

    public function testUnsupportedImagesAreRemoved()
    {
        file_put_contents($this->dir . '/output/drawing.emf', 'x');
        file_put_contents($this->dir . '/output/drawing.ps', 'x');
        MockDocvertService::$result = '<p>Hi <img src="drawing.emf" /><img src="drawing.ps" />'
            . '<img src="https://example.com/a.png" alt="" /></p>';
        $page = $this->createPage();
        $response = $this->import($page);

        $this->assertSame(200, $response->getStatusCode());
        $content = $this->reload($page)->Content;
        $this->assertStringNotContainsString('drawing', $content);
        $this->assertStringContainsString('https://example.com/a.png', $content);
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
