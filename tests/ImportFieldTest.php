<?php

namespace SilverStripe\DocumentConverter\Tests;

use FilesystemIterator;
use Page;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Filesystem;
use SilverStripe\Assets\Folder;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Upload_Validator;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Session;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\DocumentConverter\ImportField;
use SilverStripe\DocumentConverter\Tests\Stubs\FailingWriteExtension;
use SilverStripe\DocumentConverter\Tests\Stubs\MockDocvertService;
use SilverStripe\DocumentConverter\Tests\Stubs\TestPage;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\HTMLEditor\HTMLEditorConfig;
use SilverStripe\Forms\HTMLEditor\TextAreaConfig;
use SilverStripe\Versioned\Versioned;

class ImportFieldTest extends SapphireTest
{
    protected static $extra_dataobjects = [
        TestPage::class,
    ];

    protected static $required_extensions = [
        Page::class => [FailingWriteExtension::class],
    ];

    protected $usesDatabase = true;

    private string $dir;

    private string $editorConfig;

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('ImportFieldTest');
        Versioned::set_stage(Versioned::DRAFT);
        $this->logInWithPermission('ADMIN');
        $this->dir = TEMP_PATH . '/' . uniqid('ImportFieldTest');
        Filesystem::makeFolder($this->dir . '/output');
        MockDocvertService::$dir = $this->dir . '/output';
        MockDocvertService::$imported = [];
        ImportField::config()->set('importer_class', MockDocvertService::class);
        // The documents in these tests aren't real uploads
        Upload_Validator::config()->set('use_is_uploaded_file', false);
        $this->editorConfig = HTMLEditorConfig::get_active_identifier();
        MockDocvertService::$result = '<p>Intro</p><h1>One</h1><p style="color: red">First</p>'
            . "<h1>What's new</h1><p>Second</p>";
    }

    protected function tearDown(): void
    {
        FailingWriteExtension::$failingTitle = null;
        FailingWriteExtension::$failingContent = null;
        Filesystem::removeFolder($this->dir);
        MockDocvertService::$dir = null;
        HTMLEditorConfig::set_active_identifier($this->editorConfig);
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

    public function testFieldOnlyAllowsDocumentsToBeUploaded()
    {
        $field = ImportField::create('ImportedFromFile');

        // Choosing an existing file wouldn't import it
        $this->assertFalse($field->getAttachEnabled());
        // Uploads aren't changes which need to be saved with the page
        $this->assertTrue($field->hasExtraClass('no-change-track'));
        $this->assertSame(['doc', 'docx'], $field->getAllowedExtensions());
    }

    public function testOtherFileTypesAreRejected()
    {
        $page = $this->createPage();
        $response = $this->import($page, [], ['name' => 'test.pdf', 'type' => 'application/pdf']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('not allowed', json_decode($response->getBody(), true)['message']['value']);
        $this->assertSame([], MockDocvertService::$imported);
        $this->assertStringContainsString('pre-import', $this->reload($page)->Content);
    }

    public function testFilesWhichWereNotUploadedAreRejected()
    {
        // A request can claim that any file on the server is the uploaded document
        Upload_Validator::config()->set('use_is_uploaded_file', true);
        $path = $this->dir . '/secret.docx';
        copy(__DIR__ . '/fixtures/document.docx', $path);
        $page = $this->createPage();

        foreach ([[], ['KeepSource' => 1]] as $options) {
            $response = $this->import($page, $options, ['tmp_name' => $path]);

            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame('error', json_decode($response->getBody(), true)['message']['type']);
        }
        $this->assertSame([], MockDocvertService::$imported);
        $this->assertSame(0, File::get()->count());
        $this->assertStringContainsString('pre-import', $this->reload($page)->Content);
    }

    public function testMissingUploadIsReported()
    {
        $page = $this->createPage();
        foreach ([['name' => ''], ['tmp_name' => ''], ['tmp_name' => $this->dir . '/missing']] as $upload) {
            $response = $this->import($page, [], $upload);
            $this->assertSame(400, $response->getStatusCode());
            $this->assertNotSame('', json_decode($response->getBody(), true)['message']['value']);
        }
        $this->assertSame([], MockDocvertService::$imported);
    }

    public function testKeptDocumentIsPublishedWithTableOfContents()
    {
        $folder = Folder::find_or_make('Documents');
        $page = $this->createPage();
        $response = $this->import($page, [
            'SplitHeader' => 1,
            'IncludeTOC' => 1,
            'KeepSource' => 1,
            'PublishPages' => 1,
            'ChosenFolderID' => $folder->ID,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $page = $this->reload($page);
        $document = $page->ImportedFromFile();
        $this->assertSame('Documents/test.docx', $document->getFilename());
        // Links use shortcodes, as the URL of a draft file or page changes or stops working once it's published
        $this->assertStringContainsString('<a href="[file_link,id=' . $document->ID . ']"', $page->Content);
        foreach ($page->Children() as $child) {
            $this->assertStringContainsString('<a href="[sitetree_link,id=' . $child->ID . ']">', $page->Content);
        }
        $this->assertCount(2, $page->Children());
        $this->assertTrue($document->isPublished());
        $this->assertTrue($page->isPublished());
        $this->assertFalse($page->isModifiedOnDraft());
    }

    public function testKeptDocumentStaysInDraftWithoutTableOfContents()
    {
        $page = $this->createPage();
        $this->import($page, ['KeepSource' => 1, 'PublishPages' => 1]);

        $page = $this->reload($page);
        $this->assertTrue($page->ImportedFromFile()->exists());
        // Nothing links to the document, so there's no reason to make it public
        $this->assertFalse($page->ImportedFromFile()->isPublished());
        $this->assertTrue($page->isPublished());
        $this->assertFalse($page->isModifiedOnDraft());
    }

    public function testAnotherDocumentCanBeImportedAfterKeepingOne()
    {
        $page = $this->createPage();
        $this->import($page, ['KeepSource' => 1]);
        $page = $this->reload($page);
        $documentID = $page->ImportedFromFileID;
        $this->assertGreaterThan(0, $documentID);

        // The field only takes a single file, so it has to be empty for another document to be uploaded
        $field = ImportField::create('ImportedFromFile');
        $form = Form::create(Controller::create(), 'Form', FieldList::create($field), FieldList::create());
        $form->loadDataFrom($page);
        $this->assertCount(0, $field->getItems());
        $this->assertSame([], $field->getSchemaState()['data']['files']);

        // Saving the page doesn't change which document it was imported from
        $form->saveInto($page);
        $this->assertSame($documentID, $page->ImportedFromFileID);

        // The page no longer matches the kept document once a different one has been imported
        $response = $this->import($page, ['PublishPages' => 1]);
        $this->assertSame(200, $response->getStatusCode());
        $page = $this->reload($page);
        $this->assertSame(0, (int)$page->ImportedFromFileID);
        $this->assertFalse($page->isModifiedOnDraft());
    }

    public function testKeptDocumentIsReplacedByNextImport()
    {
        $page = $this->createPage();
        $options = ['KeepSource' => 1, 'IncludeTOC' => 1, 'PublishPages' => 1];
        $this->import($page, $options);
        $first = $this->reload($page)->ImportedFromFile();
        $this->assertTrue($first->isPublished());

        $this->import($page, $options);
        $second = $this->reload($page)->ImportedFromFile();
        $this->assertNotSame($first->ID, $second->ID);
        // There's only one copy of the document, and it didn't need to be renamed
        $this->assertSame(['test.docx'], File::get()->exclude('ClassName', Folder::class)->column('Name'));
        $this->assertSame($first->getFilename(), $second->getFilename());
        $this->assertNull(Versioned::get_by_stage(File::class, Versioned::LIVE)->byID($first->ID));

        // It's also removed when the next import doesn't keep its document
        $this->import($page, ['PublishPages' => 1]);
        $this->assertSame(0, File::get()->exclude('ClassName', Folder::class)->count());
    }

    public function testKeptDocumentIsLeftIfItIsStillUsed()
    {
        // The published page links to the document, and this import doesn't publish the page
        $page = $this->createPage();
        $this->import($page, ['KeepSource' => 1, 'IncludeTOC' => 1, 'PublishPages' => 1]);
        $published = $this->reload($page)->ImportedFromFileID;
        $this->import($page);
        $this->assertNotNull(File::get()->byID($published));

        // Another page links to the document
        $page = $this->createPage();
        $this->import($page, ['KeepSource' => 1]);
        $linked = $this->reload($page)->ImportedFromFileID;
        $other = $this->createPage();
        $other->Content = '<p><a href="[file_link,id=' . $linked . ']">Document</a></p>';
        $other->write();
        $this->import($page);
        $this->assertNotNull(File::get()->byID($linked));

        // Another page was imported from the document
        $page = $this->createPage();
        $this->import($page, ['KeepSource' => 1]);
        $shared = $this->reload($page)->ImportedFromFileID;
        $other = $this->createPage();
        $other->ImportedFromFileID = $shared;
        $other->write();
        $this->import($page);
        $this->assertNotNull(File::get()->byID($shared));
    }

    public function testHiddenSubpagesAreReplaced()
    {
        MockDocvertService::$result = '<p>Intro</p><h1>One</h1><p>First</p><h1>Two</h1><p>Second</p>';
        $page = $this->createPage();
        $old = $this->createChild($page, 'Old');
        $reused = $this->createChild($page, 'Two');
        foreach ([$old, $reused] as $child) {
            $child->ShowInMenus = false;
            $child->write();
        }
        $this->import($page, ['SplitHeader' => 1, 'IncludeTOC' => 1]);

        $page = $this->reload($page);
        $this->assertNull(Page::get()->byID($old->ID));
        $this->assertSame(['One', 'Two'], $page->AllChildren()->column('Title'));
        // The table of contents covers all of the document, including the page which is hidden from menus
        $this->assertStringContainsString('[sitetree_link,id=' . $reused->ID . ']', $page->Content);
    }

    public function testConfirmationMessages()
    {
        $page = $this->createPage();
        $field = $this->createField($page);
        $messages = $field->getConfirmationMessages();
        $this->assertSame('Import this document?', $messages['title']);
        // There aren't any subpages to warn about
        $this->assertArrayNotHasKey('subpages', $messages);
        $this->assertArrayNotHasKey('subpagesSplit', $messages);

        $hidden = $this->createChild($page, 'One');
        $hidden->ShowInMenus = false;
        $hidden->write();
        $messages = $this->createField($page)->getConfirmationMessages();
        $this->assertSame('Its subpage will be archived.', $messages['subpages']);
        $this->assertStringStartsWith('Its subpage will be archived, unless', $messages['subpagesSplit']);

        $this->createChild($page, 'Two');
        $field = $this->createField($page);
        $messages = $field->getConfirmationMessages();
        $this->assertSame('Its 2 subpages will be archived.', $messages['subpages']);
        $this->assertStringStartsWith('Its 2 subpages will be archived, apart from', $messages['subpagesSplit']);
        // The messages are put together by the javascript, depending on the options which are chosen
        $this->assertSame($messages, json_decode($field->getAttributes()['data-document-import-confirm'], true));

        ImportField::config()->set('confirm_import', false);
        $field = $this->createField($page);
        $this->assertSame([], $field->getConfirmationMessages());
        $this->assertArrayNotHasKey('data-document-import-confirm', $field->getAttributes());
    }

    public function testDocumentIsNotKeptWhenImportFails()
    {
        MockDocvertService::$result = ['error' => 'It broke'];
        $page = $this->createPage();
        $response = $this->import($page, ['KeepSource' => 1]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(0, File::get()->count());
        $this->assertSame(0, (int)$this->reload($page)->ImportedFromFileID);
    }

    public function testFailedImportChangesNothing()
    {
        $page = $this->createPage();
        $old = $this->createChild($page, 'Old');
        $old->publishSingle();
        $this->createImageFile($this->dir . '/output/picture.png');
        MockDocvertService::$result = '<p>Intro</p><h1>One</h1><p>First <img src="picture.png" alt="" /></p>'
            . '<h1>Two</h1><p>Second</p>';
        FailingWriteExtension::$failingTitle = 'Two';
        $response = $this->import($page, ['SplitHeader' => 1, 'PublishPages' => 1, 'KeepSource' => 1]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('This page cannot be written', json_decode($response->getBody(), true)['message']['value']);
        // The main page and the first section were written before the import failed
        $page = $this->reload($page);
        $this->assertStringContainsString('pre-import', $page->Content);
        $this->assertFalse($page->isPublished());
        $this->assertSame(['Old'], $page->AllChildren()->column('Title'));
        $this->assertTrue($this->reload($old)->isPublished());
        // The picture which was stored for the first section is gone, and not only its record
        $this->assertSame(0, File::get()->count());
        $this->assertSame([], $this->storedFiles());
    }

    public function testFailedImportKeepsThePreviousDocument()
    {
        foreach ([false, true] as $published) {
            $page = $this->createPage();
            // The document is published with the page when the page links to it, which the table of contents does
            $options = ['KeepSource' => 1, 'IncludeTOC' => 1, 'PublishPages' => (int)$published];
            MockDocvertService::$result = '<p>First</p>';
            $this->import($page, $options);
            $kept = $this->reload($page)->ImportedFromFile();
            $this->assertTrue($kept->exists());
            $this->assertSame($published, $kept->isPublished());
            $visibility = $kept->getVisibility();

            // The table of contents is written last, after the document of the last import has been discarded
            MockDocvertService::$result = '<h1>One</h1><p>Second</p>';
            FailingWriteExtension::$failingTitle = 'Parent';
            FailingWriteExtension::$failingContent = '<p><a href="[file_link';
            $response = $this->import($page, $options, ['name' => 'another.docx']);
            FailingWriteExtension::$failingTitle = null;
            FailingWriteExtension::$failingContent = null;

            $this->assertSame(400, $response->getStatusCode(), $response->getBody());
            $page = $this->reload($page);
            $this->assertStringContainsString('First', $page->Content);
            $this->assertSame($kept->ID, $page->ImportedFromFileID);
            $this->assertSame([$kept->ID], File::get()->exclude('ClassName', Folder::class)->column('ID'));
            $kept = File::get()->byID($kept->ID);
            $this->assertTrue($kept->exists(), 'The document which was kept before is still stored');
            $this->assertSame($published, $kept->isPublished());
            $this->assertSame($visibility, $kept->getVisibility());
            $this->assertSame(sha1_file(__DIR__ . '/fixtures/document.docx'), sha1($kept->getString()));
            $this->assertCount(1, $this->storedFiles());

            // It's discarded by the next import which works, and its file goes with it
            MockDocvertService::$result = '<p>Third</p>';
            $response = $this->import($page, ['PublishPages' => (int)$published]);
            $this->assertSame(200, $response->getStatusCode(), $response->getBody());
            $this->assertSame(0, File::get()->exclude('ClassName', Folder::class)->count());
            $this->assertSame([], $this->storedFiles());
            $this->assertSame([], glob(TEMP_PATH . '/documentconverter*'));
        }
    }

    public function testImportWithoutEditorRules()
    {
        // This is the default when there's no WYSIWYG editor module. It doesn't allow any elements.
        HTMLEditorConfig::set_config('documentconverter-test', new TextAreaConfig());
        HTMLEditorConfig::set_active_identifier('documentconverter-test');
        $name = uniqid('documentconverter') . '.png';
        $this->createImageFile($this->dir . '/output/' . $name);
        MockDocvertService::$result = '<p>Intro <strong>bold</strong><script>alert(1)</script></p>'
            . '<h1>One</h1><p onclick="alert(1)">First <img src="' . $name . '" /></p>'
            . '<table><tr><td colspan="2">Cell</td></tr></table>';
        $page = $this->createPage();
        $response = $this->import($page, ['SplitHeader' => 1]);

        $this->assertSame(200, $response->getStatusCode());
        $page = $this->reload($page);
        $this->assertMatchesRegularExpression('#^<p>Intro <strong>bold</strong>\s*</p>$#', trim($page->Content));
        $this->assertStringNotContainsString('alert', $page->Content);
        $this->assertSame(['One'], $page->Children()->column('Title'));
        $content = $page->Children()->first()->Content;
        $this->assertStringContainsString('<p>First [image src=', $content);
        $this->assertStringContainsString('<td colspan="2">Cell</td>', $content);
        $this->assertStringNotContainsString('onclick', $content);
    }

    /**
     * The files which are in the asset store, published or not.
     */
    private function storedFiles(): array
    {
        $files = [];
        $base = TestAssetStore::base_path();
        if (is_dir($base)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && !str_starts_with($file->getFilename(), '.')) {
                    $files[] = $file->getPathname();
                }
            }
        }
        return $files;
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

    private function createField(Page $page): ImportField
    {
        $field = ImportField::create('ImportedFromFile');
        $form = Form::create(Controller::create(), 'Form', FieldList::create($field), FieldList::create());
        $form->loadDataFrom($page);
        $form->disableSecurityToken();
        return $field;
    }

    private function import(Page $page, array $options = [], array $upload = []): HTTPResponse
    {
        // Stands in for the temporary file which PHP stores an upload in
        $tmpName = $this->dir . '/upload';
        copy(__DIR__ . '/fixtures/document.docx', $tmpName);

        $field = $this->createField($page);
        $request = new HTTPRequest('POST', '/', [], $options + ['Upload' => $upload + [
            'name' => 'test.docx',
            'size' => filesize($tmpName),
            'type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'error' => UPLOAD_ERR_OK,
            'tmp_name' => $tmpName,
        ]]);
        $request->setSession(new Session([]));
        return $field->upload($request);
    }
}
