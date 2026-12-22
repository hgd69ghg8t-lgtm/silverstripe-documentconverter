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
use SilverStripe\Forms\HTMLEditor\HTMLEditorField;
use SilverStripe\Forms\HTMLEditor\TextAreaConfig;
use SilverStripe\TinyMCE\TinyMCEConfig;
use SilverStripe\Versioned\Versioned;
use SilverStripe\View\Parsers\ShortcodeParser;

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

    private const NOTES = '<h2>Footnotes</h2><ol>'
        . '<li id="doc-footnote-1"><p>Note one. <a href="#doc-footnote-ref-1">Back to text</a></p></li>'
        . '<li id="doc-footnote-2"><p>Note two. <a href="#doc-footnote-ref-2">Back to text</a></p></li>'
        . '<li id="doc-endnote-3"><p>Note three. <a href="#doc-endnote-ref-3">Back to text</a></p></li></ol>';

    private string $dir;

    private string $editorConfig;

    /**
     * What replaced the handlers of shortcodes, to put them back.
     */
    private array $shortcodes = [];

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
        $this->shortcodes = ShortcodeParser::get('default')->getRegisteredShortcodes();
    }

    protected function tearDown(): void
    {
        foreach ($this->shortcodes as $name => $handler) {
            ShortcodeParser::get('default')->register($name, $handler);
        }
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

    /**
     * The converter in the README is Pandoc, which makes a span of each bookmark.
     */
    #[DataProvider('provideEditor')]
    public function testBookmarksOfPandocAreKept(string $editor)
    {
        $this->useEditor($editor);
        $content = $this->import(
            '<p><a href="#visitors">A</a> <a href="#fee">B</a> <a href="#alone">C</a> <a href="#within">D</a></p>'
            . '<p><span id="visitors" class="anchor"></span>Visitors: 200</p>'
            . '<p>The <span id="fee">fee</span> is $15</p>'
            // The only thing in its paragraph, which is removed for being empty
            . '<p><span id="alone" class="anchor"></span></p><h2>Costs</h2>'
            . '<p><a href="https://example.com/"><span id="within" class="anchor"></span>Website</a></p>'
        )->Content;

        foreach ([$content, $this->saveInEditor($content)] as $html) {
            $this->assertLinksWork($html);
            $xpath = $this->parse($html);
            $this->assertCount(1, $xpath->query('//p[starts-with(., "Visitors")]//*[@id="visitors"]'), $html);
            $this->assertCount(1, $xpath->query('//h2//*[@id="alone"]'), $html);
            $this->assertCount(1, $xpath->query('//a[@href="https://example.com/"][. = "Website"]'), $html);
            $this->assertMatchesRegularExpression('/The\s+fee\s+is/', strip_tags($html));
        }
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

    #[DataProvider('provideEditor')]
    public function testNumberingOfListsIsKept(string $editor)
    {
        $this->useEditor($editor);
        $rules = HTMLEditorConfig::get_active()->getElementRuleSet();
        $page = $this->import(
            '<ol start="4"><li>Four</li><li>Five</li></ol><ol type="a"><li>A</li></ol>'
            . '<ol start="3" type="I" onclick="alert(1)"><li>Three</li></ol>'
            . '<ol start="x" type="square"><li>One</li></ol><ol><li>Plain</li></ol>'
        );
        $check = function (string $content, bool $attributes) use ($editor) {
            $lists = $this->parse($content)->query('//ol');
            $this->assertCount(5, $lists, $content);
            if ($attributes) {
                $this->assertSame('4', $lists->item(0)->getAttribute('start'));
                $this->assertSame('a', $lists->item(1)->getAttribute('type'));
                $this->assertSame('3', $lists->item(2)->getAttribute('start'));
                $this->assertSame('I', $lists->item(2)->getAttribute('type'));
            }
            if ($editor === 'cms') {
                // The editor removes the attributes again, but not styles which do the same
                $style = fn (int $list, bool $item = false) => ($item
                    ? $lists->item($list)->getElementsByTagName('li')->item(0)
                    : $lists->item($list))->getAttribute('style');
                $this->assertSame('counter-set: list-item 4;', $style(0, true));
                $this->assertSame('list-style-type: lower-alpha;', $style(1));
                $this->assertSame('list-style-type: upper-roman;', $style(2));
                $this->assertSame('counter-set: list-item 3;', $style(2, true));
            } else {
                $this->assertStringNotContainsString('style=', $content);
            }
            $this->assertStringNotContainsString('onclick', $content);
            foreach ([3, 4] as $plain) {
                $this->assertCount(0, $lists->item($plain)->attributes);
            }
        };
        $check($page->Content, true);
        if ($editor === 'cms') {
            $check($this->saveInEditor($page->Content), false);
        }
        // The rules for everything else are as they were
        $this->assertEquals($rules, HTMLEditorConfig::get_active()->getElementRuleSet());
    }

    #[DataProvider('provideEditor')]
    public function testStrikethroughAndCaptionsAreKept(string $editor)
    {
        $this->useEditor($editor);
        $rules = HTMLEditorConfig::get_active()->getElementRuleSet();
        $this->createImageFile('chart.png');
        $page = $this->import(
            '<p>Was <s>ten <em>and</em></s>, <strike>twenty</strike> or <del>thirty</del>.</p>'
            . '<figure id="doc-figure"><img src="chart.png" alt="A chart" />'
            . '<figcaption id="doc-caption">Figure 1: <em>Applications</em></figcaption></figure>'
            . '<figure><figcaption><p>Above</p></figcaption><img src="chart.png" alt="B" /></figure>'
        );
        $line = $editor === 'cms' ? '<span style="text-decoration: line-through;">%s</span>' : '<s>%s</s>';
        $contents = [$page->Content];
        if ($editor === 'cms') {
            $contents[] = $this->saveInEditor($page->Content);
        }
        foreach ($contents as $content) {
            foreach (['ten <em>and</em>', 'twenty', 'thirty'] as $text) {
                $this->assertStringContainsString(sprintf($line, $text), $content);
            }
            $this->assertStringNotContainsString('<fig', $content);
            $this->assertMatchesRegularExpression(
                '#<p id="doc-figure">\s*\[image [^\]]*alt="A chart"[^\]]*\]\s*</p>\s*'
                    . '<p id="doc-caption">Figure 1:\s+<em>Applications</em></p>\s*'
                    . '<p>Above</p>\s*<p>\s*\[image [^\]]*\]\s*</p>#',
                $content
            );
        }
        $this->assertEquals($rules, HTMLEditorConfig::get_active()->getElementRuleSet());
    }

    public function testElementsTheEditorAllowsAreLeftAlone()
    {
        $config = new TextAreaConfig();
        $config->setElementRulesFromArray(array_fill_keys(
            ['p', 'ol', 'li', 's', 'figure', 'figcaption', 'img'],
            ['attributes' => array_fill_keys(['start', 'type', 'style', 'src', 'alt'], true)]
        ));
        HTMLEditorConfig::set_config('content-test', $config);
        HTMLEditorConfig::set_active_identifier('content-test');
        $this->createImageFile('chart.png');
        $content = $this->import(
            '<p><s>Old</s></p><ol start="4" type="a"><li>Four</li></ol>'
            . '<figure><img src="chart.png" alt="A" /><figcaption>Caption</figcaption></figure>'
        )->Content;

        $this->assertStringContainsString('<s>Old</s>', $content);
        $this->assertMatchesRegularExpression('#<ol start="4" type="a">\s*<li>Four</li>#', $content);
        $this->assertMatchesRegularExpression('#<figure>\s*\[image .*\]\s*<figcaption>Caption</figcaption>#', $content);
    }

    public static function provideShortcodeText(): array
    {
        $cases = [
            'enclosing' => ['<p>[embed url="http://internal-host/"]http://internal-host/[/embed]</p>'],
            'picture' => ['<p>[image id="%d"]</p>'],
            'links' => ['<p>[file_link,id=%1$d] [sitetree_link,id=%1$d]</p>'],
            'already escaped' => ['<p>[[image id="%d"]] [[embed]http://internal-host/[/embed]]</p>'],
            'in pieces' => [
                '<p>[<font color="red">image</font> id="%d"] [<a>embed</a>]http://internal-host/[/embed]</p>'
            ],
            'around markup' => ['<p>[image alt="<strong>x</strong>" id="%d"]</p>'],
            'heading' => ['<h1>[embed]http://internal-host/[/embed]</h1><p>[image id="%d"]</p>'],
            'attribute' => ['<p><a href="[file_link,id=%1$d]" title="[file_link,id=%1$d]">Link</a></p>'],
        ];
        $all = [];
        foreach ($cases as $name => $case) {
            foreach (static::provideEditor() as $editor => $config) {
                $all["$name, $editor"] = [...$config, ...$case];
            }
        }
        return $all;
    }

    #[DataProvider('provideShortcodeText')]
    public function testTextWhichLooksLikeAShortcodeStaysText(string $editor, string $html)
    {
        $this->useEditor($editor);
        $calls = $this->watchShortcodes();
        $this->createImageFile('own.png');
        $html = sprintf($html, 5) . '<p>Own: <img src="own.png" alt="Own" /></p>';

        foreach ([[], ['IncludeTOC' => 1], ['SplitHeader' => 1, 'IncludeTOC' => 1]] as $options) {
            $page = $this->import($html, $options);
            foreach ([$page, ...$page->AllChildren()] as $imported) {
                $calls->exchangeArray([]);
                // Opening a page in the CMS and saving it again doesn't bring it to life either
                foreach ([$imported->Content, $this->saveInEditor($imported->Content)] as $content) {
                    $imported->Content = $content;
                    $rendered = $imported->obj('Content')->forTemplate();
                    foreach ($calls as $call) {
                        $this->assertContains($call, ['image Own', 'sitetree_link'], "$call from $content");
                    }
                }
                if ($imported === $page && $page->AllChildren()->exists()) {
                    $this->assertContains('sitetree_link', (array)$calls, 'The table of contents links to subpages');
                }
                if (!$options) {
                    // The import's own shortcode still works, and the text can still be read
                    $this->assertContains('image Own', (array)$calls);
                    $text = html_entity_decode(strip_tags($html));
                    foreach (['[image', '[embed', '[/embed]', 'http://internal-host/'] as $part) {
                        if (str_contains($text, $part)) {
                            $this->assertStringContainsString($part, $this->readable($rendered));
                        }
                    }
                }
            }
        }
    }

    public static function provideSplit(): array
    {
        $cases = [];
        foreach ([1, 2] as $level) {
            foreach (static::provideEditor() as $name => $editor) {
                $cases["heading $level, $name"] = [$level, ...$editor];
            }
        }
        return $cases;
    }

    #[DataProvider('provideSplit')]
    public function testNotesMoveToThePageWhichRefersToThem(int $level, string $editor)
    {
        $this->useEditor($editor);
        $ref = fn (string $id, int $number) => '<sup><a href="#doc-' . $id . '-' . $number . '" id="doc-' . $id
            . '-ref-' . $number . '">[' . $number . ']</a></sup>';
        $page = $this->import(
            "<p>Intro{$ref('footnote', 1)}</p>"
            . "<h$level id=\"doc-one\">One{$ref('footnote', 2)}</h$level><p>First</p>"
            . "<h$level>Two</h$level><p>Second</p>"
            . "<h$level>Three</h$level><p>Third{$ref('endnote', 3)}</p>" . static::NOTES,
            ['SplitHeader' => $level],
            $result
        );

        $children = $page->AllChildren()->sort('Sort')->toArray();
        $this->assertSame(['One', 'Two', 'Three'], array_column(array_map(fn ($c) => $c->toMap(), $children), 'Title'));
        $expected = ['Note one' => $page, 'Note two' => $children[0], 'Note three' => $children[2]];
        foreach ([$page, ...$children] as $imported) {
            foreach ($expected as $note => $home) {
                $this->assertSame($home === $imported, str_contains($imported->Content, $note), $imported->Content);
            }
            $this->assertLinksWork($imported->Content);
        }
        // They keep their numbers, under a heading which says what they are
        $this->assertStringContainsString('<h2>Footnotes</h2>', $page->Content);
        $heading = $level + 1;
        $this->assertStringContainsString("<h$heading>Footnotes</h$heading>", $children[0]->Content);
        $this->assertStringContainsString("<h$heading>Endnotes</h$heading>", $children[2]->Content);
        $this->assertStringContainsString('<ol start="2"', $children[0]->Content);
        $this->assertStringContainsString('<ol start="3"', $children[2]->Content);
        $this->assertStringNotContainsString('<ol', $children[1]->Content);
        $this->assertSame([0, 0, []], [$result['removedLinks'], $result['unplacedNotes'], $result['notices']]);
    }

    public function testNotesOfAPageDoNotNeedToFollowEachOther()
    {
        $page = $this->import(
            '<h1>One</h1><p><a href="#doc-footnote-1" id="doc-footnote-ref-1">[1]</a> '
            . '<a href="#doc-endnote-3" id="doc-endnote-ref-3">[3]</a></p>'
            . '<h1>Two</h1><p><a href="#doc-footnote-2" id="doc-footnote-ref-2">[2]</a></p>' . static::NOTES,
            ['SplitHeader' => 1]
        );
        $children = $page->AllChildren()->sort('Sort')->toArray();
        $lists = $this->parse($children[0]->Content)->query('//ol');
        $this->assertCount(2, $lists);
        $this->assertSame('3', $lists->item(1)->getAttribute('start'));
        $this->assertStringContainsString('<h2>Footnotes and endnotes</h2>', $children[0]->Content);
        $this->assertStringContainsString('Note two', $children[1]->Content);
        array_map(fn ($child) => $this->assertLinksWork($child->Content), $children);
    }

    public function testLinksToOtherPagesAreRemovedAndReported()
    {
        $page = $this->import(
            '<h1 id="doc-one">One</h1><p><a href="#doc-footnote-1" id="doc-footnote-ref-1">[1]</a> '
            . '<a href="#doc-two">See two</a> <a href="#doc-one">Top</a></p><h1 id="doc-two">Two</h1>'
            . '<p>Second <a href="#doc-footnote-1">[1]</a> <a href="#doc-missing">Missing</a></p>' . static::NOTES,
            ['SplitHeader' => 1],
            $result
        );
        [$one, $two] = $page->AllChildren()->sort('Sort')->toArray();
        $this->assertStringContainsString('Note one', $one->Content);
        $this->assertStringContainsString('See two', $one->Content);
        $this->assertStringNotContainsString('#doc-two', $one->Content);
        $this->assertStringContainsString('<a href="#doc-one">Top</a>', $one->Content);
        $this->assertLinksWork($one->Content);
        // Nothing refers to these two, so they're with the last section
        $this->assertStringContainsString('Note two', $two->Content);
        $this->assertStringContainsString('Note three', $two->Content);
        $this->assertStringContainsString('Second [1]', $two->Content);
        $this->assertStringNotContainsString('#doc-footnote', $two->Content);
        // This one didn't lead anywhere in the document either
        $this->assertStringContainsString('#doc-missing', $two->Content);

        $this->assertSame(4, $result['removedLinks']);
        $this->assertSame(2, $result['unplacedNotes']);
        $this->assertCount(2, $result['notices']);
        $this->assertStringContainsString('4', $result['notices'][0]);
    }

    /**
     * The converter in the README is Pandoc. Its notes have other ids, and are in an element of their own.
     */
    #[DataProvider('provideWrapper')]
    public function testNotesOfPandocMoveToo(string $editor, array $extraElements, string $wrapper)
    {
        $this->useEditor($editor);
        if ($extraElements) {
            $elements = array_fill_keys(['p', 'h1', 'h2', 'ol', 'li', 'sup', 'hr', 'a', ...$extraElements], [
                'attributes' => array_fill_keys(['id', 'href', 'start', 'role'], true),
            ]);
            HTMLEditorConfig::set_config('content-test', (new TextAreaConfig())->setElementRulesFromArray($elements));
            HTMLEditorConfig::set_active_identifier('content-test');
        }
        $ref = fn (int $number) => '<a href="#fn' . $number . '" class="footnote-ref" id="fnref' . $number
            . '" role="doc-noteref"><sup>' . $number . '</sup></a>';
        $note = fn (int $number, string $text) => '<li id="fn' . $number . '"><p>' . $text . '<a href="#fnref' . $number
            . '" class="footnote-back" role="doc-backlink">↩︎</a></p></li>';
        $page = $this->import(
            "<p>Intro{$ref(1)}</p><h1 id=\"one\">One{$ref(2)}</h1><p>First</p><h1 id=\"two\">Two</h1><p>Second</p>"
            . "<$wrapper id=\"footnotes\" class=\"footnotes\" role=\"doc-endnotes\"><hr /><ol>"
            . $note(1, 'Note one.') . $note(2, 'Note two.') . $note(3, 'Note three.') . "</ol></$wrapper>",
            ['SplitHeader' => 1],
            $result
        );

        [$one, $two] = $page->AllChildren()->sort('Sort')->toArray();
        // The number of a note isn't part of the title
        $this->assertSame('One', $one->Title);
        $expected = ['Note one' => $page, 'Note two' => $one, 'Note three' => $two];
        foreach ([$page, $one, $two] as $imported) {
            foreach ($expected as $text => $home) {
                $this->assertSame($home === $imported, str_contains($imported->Content, $text), $imported->Content);
            }
            $this->assertLinksWork($imported->Content);
            $this->assertStringContainsString('<h2>Footnotes</h2>', $imported->Content);
            // What was around the list is gone, along with the line above it
            $this->assertStringNotContainsString('<hr', $imported->Content);
            $this->assertStringNotContainsString("<$wrapper", $imported->Content);
        }
        // Nothing refers to the third note, so there's no way back from it
        $this->assertSame([1, 1], [$result['removedLinks'], $result['unplacedNotes']]);
    }

    public static function provideWrapper(): array
    {
        return [
            'TinyMCE' => ['cms', [], 'aside'],
            'no editor rules' => ['none', [], 'aside'],
            'editor which allows aside' => ['none', ['aside'], 'aside'],
            'editor which allows section' => ['none', ['section'], 'section'],
        ];
    }

    public function testNotesStayWhereTheyAreWithoutSplitting()
    {
        $content = $this->import(
            '<h1>One</h1><p><a href="#doc-footnote-1" id="doc-footnote-ref-1">[1]</a></p>' . static::NOTES,
            [],
            $result
        )->Content;
        $this->assertStringContainsString('<h2>Footnotes</h2>', $content);
        $this->assertStringContainsString('Note three', $content);
        $this->assertSame([], $result['notices']);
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

    /**
     * What's left of content once a page has been opened in the CMS and saved. This is the server's part of it: the
     * checks in tests/browser include what TinyMCE itself does.
     */
    private function saveInEditor(string $content): string
    {
        if (!HTMLEditorConfig::get_active()->getElementRuleSet()->getElementRules()) {
            return $content;
        }
        $page = TestPage::create();
        // The value is set when the page is opened, and again from what is sent when it's saved
        $field = HTMLEditorField::create('Content')->setValue($content);
        $field->setValue($field->getValue())->saveInto($page);
        return $page->Content;
    }

    /**
     * Replace the handlers of shortcodes with ones that only take note of being called.
     */
    private function watchShortcodes(): \ArrayObject
    {
        $calls = new \ArrayObject();
        foreach (array_keys($this->shortcodes) as $name) {
            ShortcodeParser::get('default')->register($name, function ($attributes) use ($name, $calls) {
                $calls[] = trim($name . ' ' . ($attributes['alt'] ?? ''));
                return 'called';
            });
        }
        return $calls;
    }

    /**
     * Text the way it's read, without the characters which can't be seen.
     */
    private function readable(string $html): string
    {
        return str_replace("\u{2060}", '', html_entity_decode(strip_tags($html)));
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

    private function createImageFile(string $name): void
    {
        imagepng(imagecreatetruecolor(2, 2), $this->dir . '/output/' . $name);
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
