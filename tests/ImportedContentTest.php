<?php

namespace SilverStripe\DocumentConverter\Tests;

use DOMDocument;
use DOMXPath;
use Page;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\Filesystem;
use SilverStripe\Assets\Upload_Validator;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\DocumentConverter\ImportField;
use SilverStripe\DocumentConverter\Tests\Stubs\MockDocvertService;
use SilverStripe\DocumentConverter\Tests\Stubs\TestPage;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\HTMLEditor\HTMLEditorConfig;
use SilverStripe\Forms\HTMLEditor\TextAreaConfig;
use SilverStripe\TinyMCE\TinyMCEConfig;
use SilverStripe\Versioned\Versioned;

/**
 * What the HTML of a document becomes once it's the content of a page: with the rules of the TinyMCE editor, and with
 * those which are used when the editor doesn't have any.
 */
class ImportedContentTest extends SapphireTest
{
    protected static $extra_dataobjects = [
        TestPage::class,
    ];

    protected $usesDatabase = true;

    private string $dir;

    private string $editorConfig;

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('ImportedContentTest');
        Versioned::set_stage(Versioned::DRAFT);
        $this->logInWithPermission('ADMIN');
        $this->dir = TEMP_PATH . '/' . uniqid('ImportedContentTest');
        Filesystem::makeFolder($this->dir . '/output');
        MockDocvertService::$dir = $this->dir . '/output';
        ImportField::config()->set('importer_class', MockDocvertService::class);
        // The documents in these tests aren't real uploads
        Upload_Validator::config()->set('use_is_uploaded_file', false);
        $this->editorConfig = HTMLEditorConfig::get_active_identifier();
    }

    protected function tearDown(): void
    {
        Filesystem::removeFolder($this->dir);
        MockDocvertService::$dir = null;
        HTMLEditorConfig::set_active_identifier($this->editorConfig);
        TestAssetStore::reset();
        parent::tearDown();
    }

    public static function provideEditor(): array
    {
        return [
            'TinyMCE' => ['cms'],
            'no editor rules' => ['none'],
        ];
    }

    #[DataProvider('provideEditor')]
    public function testTextOfAnchorsIsKept(string $editor)
    {
        $this->useEditor($editor);
        $content = $this->import(
            '<p>Before <a>text <em>in an</em> <a id="">anchor</a></a> after</p><h2><a>Heading</a></h2>'
        )->Content;

        $this->assertStringContainsString('<p>Before text <em>in an</em> anchor after</p>', $content);
        $this->assertStringContainsString('<h2>Heading</h2>', $content);
    }

    #[DataProvider('provideEditor')]
    public function testLinkTargetsAreKept(string $editor)
    {
        $this->useEditor($editor);
        $content = $this->import(
            '<p><a href="#doc-a">A</a> <a href="#b">B</a> <a href="#doc-c">C</a> <a href="#doc-d">D</a></p>'
            . '<p><a id="doc-a"></a>First</p><p><a name="b">Second</a></p>'
            // The only thing in its paragraph, which is removed for being empty
            . '<p><a id="doc-c"></a></p><p>Third</p>'
            . '<h2><a id="doc-d"></a></h2>'
            . '<p>A <a>plain <em>anchor</em></a> and <a id="doc-e" href="javascript:alert(1)">unsafe</a></p>'
        )->Content;

        $xpath = $this->parse($content);
        foreach (['doc-a', 'b', 'doc-c', 'doc-d', 'doc-e'] as $id) {
            $this->assertCount(1, $xpath->query("//a[@id='$id' or @name='$id']"), "$id in $content");
        }
        $this->assertStringContainsString('A plain <em>anchor</em> and', $content);
        $this->assertStringContainsString('unsafe', $content);
        $this->assertStringNotContainsString('javascript', $content);
        $this->assertCount(0, $xpath->query('//h2'), 'Empty headings are still removed');
        $this->assertCount(5, $xpath->query('//p'), 'Empty paragraphs are still removed');
    }

    #[DataProvider('provideEditor')]
    public function testIdsAreKeptOnWhateverLinksCanLeadTo(string $editor)
    {
        $this->useEditor($editor);
        $content = $this->import(
            '<p id="doc-p">P</p><ol><li id="doc-li">Li</li></ol><blockquote id="doc-quote"><p>Q</p></blockquote>'
            . '<table id="doc-table"><tr><th id="doc-th">Th</th></tr><tr><td id="doc-td">Td</td></tr></table>'
        )->Content;

        $xpath = $this->parse($content);
        $ids = ['doc-p' => 'p', 'doc-li' => 'li', 'doc-quote' => 'blockquote', 'doc-table' => 'table'];
        foreach ($ids + ['doc-th' => 'th', 'doc-td' => 'td'] as $id => $element) {
            $this->assertCount(1, $xpath->query("//{$element}[@id='$id']"), "$id in $content");
        }
    }

    #[DataProvider('provideEditor')]
    public function testTableOfContentsKeepsTheIdsOfHeadings(string $editor)
    {
        $this->useEditor($editor);
        $content = $this->import(
            '<p><a href="#doc-_Toc123">See two</a></p><h1>One</h1><h1 id="doc-_Toc123">Two</h1>'
            . '<h2 id="doc-_Toc456">Three</h2><h2>Four</h2>',
            ['IncludeTOC' => 1]
        )->Content;

        $this->assertStringContainsString('<a href="#h1.1">One</a>', $content);
        $this->assertStringContainsString('<a href="#doc-_Toc123">Two</a>', $content);
        $this->assertStringContainsString('<a href="#doc-_Toc456">Three</a>', $content);
        $this->assertStringContainsString('<a href="#h2.2">Four</a>', $content);
        $this->assertLinksWork($content);
    }

    /**
     * Use the rules of the TinyMCE editor ("cms"), or an editor which doesn't say what it allows.
     */
    private function useEditor(string $editor): void
    {
        if ($editor === 'cms') {
            if (!HTMLEditorConfig::get('cms') instanceof TinyMCEConfig) {
                $this->markTestSkipped('silverstripe/htmleditor-tinymce is not installed');
            }
        } else {
            HTMLEditorConfig::set_config($editor, new TextAreaConfig());
        }
        HTMLEditorConfig::set_active_identifier($editor);
    }

    private function assertLinksWork(string $content): void
    {
        $xpath = $this->parse($content);
        foreach ($xpath->query('//a[starts-with(@href, "#")]') as $link) {
            $id = substr($link->getAttribute('href'), 1);
            $this->assertCount(1, $xpath->query("//*[@id='$id']"), "$id in $content");
        }
    }

    private function parse(string $content): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . $content . '</body>', LIBXML_NOERROR);
        return new DOMXPath($document);
    }

    /**
     * Import HTML as the content of a new page, and get that page.
     *
     * @param array|null $result Set to what the server answered.
     */
    private function import(string $html, array $options = [], ?array &$result = null): Page
    {
        // The import removes the folder with the pictures, so give it a copy
        $output = MockDocvertService::$dir;
        MockDocvertService::$dir = $this->dir . '/' . uniqid();
        Filesystem::makeFolder(MockDocvertService::$dir);
        foreach (glob($output . '/*') as $file) {
            copy($file, MockDocvertService::$dir . '/' . basename($file));
        }
        MockDocvertService::$result = $html;
        $page = TestPage::create(['Title' => 'Parent']);
        $page->write();
        $upload = $this->dir . '/upload';
        copy(__DIR__ . '/fixtures/document.docx', $upload);

        $field = ImportField::create('ImportedFromFile');
        $form = Form::create(Controller::create(), 'Form', FieldList::create($field), FieldList::create());
        $form->loadDataFrom($page);
        $form->disableSecurityToken();
        $request = new HTTPRequest('POST', '/', [], $options + ['Upload' => [
            'name' => 'test.docx',
            'size' => filesize($upload),
            'type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'error' => UPLOAD_ERR_OK,
            'tmp_name' => $upload,
        ]]);
        $request->setSession(new Session([]));
        $response = $field->upload($request);
        MockDocvertService::$dir = $output;
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $result = json_decode($response->getBody(), true)[0];
        return Page::get()->byID($page->ID);
    }
}
