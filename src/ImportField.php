<?php

namespace SilverStripe\DocumentConverter;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Page;
use SilverStripe\AssetAdmin\Forms\UploadField;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Forms\HTMLEditor\HTMLEditorAttributeRule;
use SilverStripe\Forms\HTMLEditor\HTMLEditorConfig;
use SilverStripe\Forms\HTMLEditor\HTMLEditorElementRule;
use SilverStripe\Forms\HTMLEditor\HTMLEditorRuleSet;
use SilverStripe\Forms\HTMLEditor\HTMLEditorSanitiser;
use SilverStripe\Forms\HTMLEditor\TextAreaConfig;
use SilverStripe\Versioned\Versioned;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataObjectInterface;
use SilverStripe\View\Parsers\HTMLValue;
use SilverStripe\View\Parsers\ShortcodeParser;
use Throwable;
use Tidy;

/**
 * DocumentImporterField is built on top of UploadField to access a document
 * conversion capabilities. The original field is stripped down to allow only
 * uploads from the user's computer, and triggers the conversion when the upload
 * is completed.
 *
 * The file upload has additional parameters injected. They are set by the user
 * through the fields provided on the DocumentImportField:
 *
 * * SplitHeader: if enabled, scans the document looking for H1 or H2 headers and
 *   puts each subsection into separate page. The first part of the document until
 *   the first header occurence is added to the current page.
 * * KeepSource: prevents the removal of the uploaded document, and stores its ID
 *   in the has_one relationship on the parent page (see the
 *   DocumentImportField::__construct for how to configure the name of this has_one)
 * * ChosenFolderID: directory to be used for storing the original document and the
 *   image files that come along with the document.
 * * PublishPages: whether the current and the chapter pages should be published.
 * * IncludeTOC: builds a table of contents and puts it into the parent page. This
 *   could potentially replace the document content from before the first heading.
 *   Also, if the KeepSource is enabled, it will inject the document link into this
 *   page.
 *
 *  Caveat: there is some coupling between the above parameters.
 */
class ImportField extends UploadField
{
    /**
     * The styles which do the same as the "type" attribute of a list.
     */
    private const LIST_STYLES = [
        'a' => 'lower-alpha',
        'A' => 'upper-alpha',
        'i' => 'lower-roman',
        'I' => 'upper-roman',
    ];

    /**
     * The ID of a footnote or an endnote, which conversion services give to its item in the list of notes. Pandoc's
     * are "fn1", and others are "doc-footnote-1" or "doc-endnote-1".
     */
    private const NOTE_ID = '/^(doc-(footnote|endnote)-|fn\d+$)/';

    /**
     * XPath for the elements which text can go straight into.
     */
    private const TEXT_BLOCK = 'self::p or self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6 '
        . 'or self::li or self::td or self::th';

    private static $allowed_actions = ['upload'];

    private static $importer_class = ServiceConnector::class;

    /**
     * File extensions which can be imported. Set an extension to false to disallow it.
     * Extensions also need to be in SilverStripe\Assets\File.allowed_extensions to keep the original document.
     *
     * @config
     */
    private static array $allowed_extensions = [
        'doc' => true,
        'docx' => true,
    ];

    /**
     * Ask the user to confirm an import before it starts, as it replaces the page's content and subpages.
     *
     * @config
     */
    private static bool $confirm_import = true;

    /**
     * Elements and attributes to keep when the HTML editor doesn't say which ones it allows, which is the case
     * when there's no WYSIWYG editor module installed. Otherwise the editor's own rules are used.
     * Set an element to false to disallow it.
     *
     * @config
     */
    private static array $fallback_valid_elements = [
        'p' => ['id'],
        'br' => [],
        'h1' => ['id'],
        'h2' => ['id'],
        'h3' => ['id'],
        'h4' => ['id'],
        'h5' => ['id'],
        'h6' => ['id'],
        'strong' => [],
        'b' => [],
        'em' => [],
        'i' => [],
        'u' => [],
        's' => [],
        'sub' => [],
        'sup' => [],
        'blockquote' => ['id'],
        'pre' => [],
        'code' => [],
        'hr' => [],
        'ul' => [],
        'ol' => ['start', 'type'],
        'li' => ['id'],
        'dl' => [],
        'dt' => [],
        'dd' => [],
        'a' => ['href', 'title', 'id', 'name'],
        'img' => ['src', 'alt', 'title', 'width', 'height'],
        'table' => ['id'],
        'caption' => [],
        'thead' => [],
        'tbody' => [],
        'tfoot' => [],
        'tr' => [],
        'th' => ['colspan', 'rowspan', 'scope', 'id'],
        'td' => ['colspan', 'rowspan', 'id'],
    ];

    /**
     * Child pages which existed before the import and haven't been reused by it, keyed by ID.
     */
    private array $unusedChildren = [];

    /**
     * IDs of the child pages which have been written by the current import.
     */
    private array $writtenChildIDs = [];

    /**
     * Files which have been stored by the current import. They're removed again if it fails.
     *
     * @var File[]
     */
    private array $storedFiles = [];

    /**
     * The number of links the current import removed, as they lead to something which is now on another page.
     */
    private int $removedLinks = 0;

    /**
     * The number of footnotes and endnotes which the current import couldn't find a reference to.
     */
    private int $unplacedNotes = 0;

    /**
     * The file of the document which the current import discarded: its "Filename", "Hash" and "Visibility", and
     * the "Path" of a copy of it.
     */
    private ?array $discardedAsset = null;

    /**
     * The shortcodes which the current import has made, keyed by the text that stands in for each of them until the
     * content is written. That tells them apart from text in the document which looks like a shortcode.
     */
    private array $shortcodes = [];

    public function __construct($name, $title = null, ?SS_List $items = null)
    {
        parent::__construct($name, $title, $items);
        // Documents are imported as they're uploaded. Choosing a file from the CMS wouldn't import anything.
        $this->setAttachEnabled(false);
        // Nothing in this field is saved with the page, so uploads shouldn't mark the page as having changes
        $this->addExtraClass('no-change-track');
        $this->setAllowedExtensions(array_keys(array_filter(static::config()->get('allowed_extensions'))));
    }

    /**
     * This field only receives documents to import. It doesn't show the document which was kept for the page,
     * as the field would then be full, and another document couldn't be imported.
     */
    public function setValue($value, $record = null)
    {
        return $this;
    }

    /**
     * The import sets which document the page was imported from, so there's nothing to save with the page.
     */
    public function saveInto(DataObjectInterface $record)
    {
    }

    public function getAttributes()
    {
        $attributes = parent::getAttributes();
        $messages = $this->getConfirmationMessages();
        if ($messages) {
            $attributes['data-document-import-confirm'] = json_encode($messages);
        }
        return $attributes;
    }

    /**
     * Get the parts of the message which asks the user to confirm an import. Which of them are shown depends
     * on the import options, so they're put together in the browser.
     *
     * @return array Empty if imports don't need to be confirmed.
     */
    public function getConfirmationMessages(): array
    {
        if (!static::config()->get('confirm_import')) {
            return [];
        }

        $messages = [
            'title' => _t(__CLASS__ . '.CONFIRM_TITLE', 'Import this document?'),
            'content' => _t(__CLASS__ . '.CONFIRM_CONTENT', 'It will replace the content of this page.'),
            'publish' => _t(__CLASS__ . '.CONFIRM_PUBLISH', 'The changes will be published straight away.'),
        ];

        $page = $this->form ? $this->form->getRecord() : null;
        $count = $page instanceof DataObject && $page->isInDB() && $page->hasMethod('AllChildren')
            ? $page->AllChildren()->count()
            : 0;
        if ($count) {
            $messages['subpages'] = _t(
                __CLASS__ . '.CONFIRM_SUBPAGES',
                'Its subpage will be archived.|Its {count} subpages will be archived.',
                ['count' => $count]
            );
            $messages['subpagesSplit'] = _t(
                __CLASS__ . '.CONFIRM_SUBPAGES_SPLIT',
                'Its subpage will be archived, unless the document has a section with the same title.|'
                    . 'Its {count} subpages will be archived, apart from those with the same title as a section '
                    . 'of the document.',
                ['count' => $count]
            );
        }
        return $messages;
    }

    /**
     * Process the document immediately upon upload.
     */
    public function upload(HTTPRequest $request)
    {
        if ($this->isDisabled() || $this->isReadonly()) {
            return $this->httpError(403);
        }

        // Protect against CSRF on destructive action
        $token = $this->getForm()->getSecurityToken();
        if (!$token->checkRequest($request)) {
            return $this->httpError(400);
        }

        $tmpfile = $request->postVar('Upload');

        // Check if the file has been uploaded into the temporary storage.
        if (!is_array($tmpfile) || empty($tmpfile['name']) || !is_string($tmpfile['name'])) {
            return $this->errorResponse(_t(
                'SilverStripe\\AssetAdmin\\Forms\\UploadField.FIELDNOTSET',
                'File information not found'
            ));
        }

        // The details of the upload come from the request, so make sure it really is a file which has just been
        // uploaded. Otherwise it could be the path of any other file on the server.
        $upload = $this->getUpload();
        $upload->clearErrors();
        $tmpName = $tmpfile['tmp_name'] ?? '';
        // There's no temporary file when PHP has rejected the upload, which the validator gives the reason for.
        $isValid = is_string($tmpName)
            && ($tmpName === '' || is_file($tmpName))
            && $upload->validate($tmpfile)
            && $tmpName !== '';
        if (!$isValid) {
            $errors = $upload->getErrors();
            $upload->clearErrors();
            return $this->errorResponse(implode(' ', $errors) ?: _t(
                'SilverStripe\\AssetAdmin\\Forms\\UploadField.FIELDNOTSET',
                'File information not found'
            ));
        }

        // Get options for this import.
        $splitHeader = (int)$request->postVar('SplitHeader');
        $keepSource = (bool)$request->postVar('KeepSource');
        $chosenFolderID = (int)$request->postVar('ChosenFolderID');
        $publishPages = $request->postVar('PublishPages') && $this->form->getRecord()->canPublish();
        $includeTOC = (bool)$request->postVar('IncludeTOC');

        // Process the document and write the page. Either all of it happens or none of it: pages which were
        // written or archived before something failed are put back, and files which were stored are removed.
        $this->storedFiles = [];
        $this->discardedAsset = null;
        $this->shortcodes = [];
        $this->removedLinks = 0;
        $this->unplacedNotes = 0;
        try {
            DB::get_conn()->withTransaction(function () use (
                $tmpfile,
                $splitHeader,
                $keepSource,
                $chosenFolderID,
                $publishPages,
                $includeTOC,
                $upload
            ) {
                $importResult = $this->importFromPOST($tmpfile, $splitHeader, $publishPages, $chosenFolderID);
                if (is_array($importResult) && isset($importResult['error'])) {
                    // Thrown rather than returned, so that anything which was written is undone
                    throw new ValidationException($importResult['error']);
                }

                // The document is only kept once it has been imported, so that failed imports don't leave files
                // behind.
                $page = $this->form->getRecord();
                $this->discardPreviousDocument($publishPages);
                $preservedDocument = null;
                $changed = false;
                if ($keepSource) {
                    $preservedDocument = $this->preserveSourceDocument($tmpfile, $chosenFolderID);
                    if (!$preservedDocument) {
                        $errors = $upload->getErrors();
                        $upload->clearErrors();
                        throw new ValidationException(implode(' ', $errors));
                    }
                    $changed = true;
                } elseif ($page->ImportedFromFileID) {
                    // The page no longer has the content of the document which was kept by an earlier import
                    $page->ImportedFromFileID = 0;
                    $page->write();
                    $changed = true;
                }

                if ($includeTOC) {
                    $this->writeTOC($publishPages, $preservedDocument);
                } elseif ($changed && $publishPages) {
                    // The page has changed since it was published by the import
                    $page->publishRecursive();
                }
            });
        } catch (ValidationException $e) {
            $this->undoFileChanges();
            return $this->errorResponse($e->getMessage());
        } catch (Throwable $e) {
            $this->undoFileChanges();
            throw $e;
        }
        $this->storedFiles = [];
        $this->removeDiscardedCopy();

        // Don't include an "error" key here, UploadField treats its presence as a failed upload.
        return $this->jsonResponse([[
            'name' => $tmpfile['name'],
            'size' => $tmpfile['size'] ?? null,
            'type' => $tmpfile['type'] ?? null,
            'removedLinks' => $this->removedLinks,
            'unplacedNotes' => $this->unplacedNotes,
            'notices' => $this->getNotices(),
        ]]);
    }

    /**
     * What to tell the user about an import which worked.
     *
     * @return string[]
     */
    private function getNotices(): array
    {
        $notices = [];
        if ($this->removedLinks) {
            $notices[] = _t(
                __CLASS__ . '.LINKS_REMOVED',
                'The document was imported. Links to a place which is now on another page were removed, '
                    . 'and their text was kept: {count}.',
                ['count' => $this->removedLinks]
            );
        }
        if ($this->unplacedNotes) {
            $notices[] = _t(
                __CLASS__ . '.NOTES_UNPLACED',
                'The document was imported. Footnotes or endnotes without a reference in the text were put on '
                    . 'the last page: {count}.',
                ['count' => $this->unplacedNotes]
            );
        }
        return $notices;
    }

    /**
     * Put the stored files back the way they were before an import that failed. The database changes of the
     * import have already been undone, which the file store isn't part of.
     */
    private function undoFileChanges(): void
    {
        // The records of the files which the import stored are gone
        foreach ($this->storedFiles as $file) {
            $file->deleteFile();
        }
        $this->storedFiles = [];

        // The record of the document which the import discarded is back, so put its file back as well
        $asset = $this->discardedAsset;
        if ($asset) {
            Injector::inst()->get(AssetStore::class)->setFromLocalFile(
                $asset['Path'],
                $asset['Filename'],
                $asset['Hash'],
                null,
                ['conflict' => AssetStore::CONFLICT_OVERWRITE, 'visibility' => $asset['Visibility']]
            );
        }
        $this->removeDiscardedCopy();
    }

    /**
     * Remove the copy which was made of the document that the import discarded.
     */
    private function removeDiscardedCopy(): void
    {
        if ($this->discardedAsset && is_file($this->discardedAsset['Path'])) {
            unlink($this->discardedAsset['Path']);
        }
        $this->discardedAsset = null;
    }

    /**
     * Archive the document which was kept by the last import of this page, so that a copy isn't left in the CMS
     * for every import. It's left alone if anything else uses it.
     *
     * @param bool $published Whether the import has published the page.
     */
    private function discardPreviousDocument(bool $published): void
    {
        $page = $this->form->getRecord();
        $document = $page->ImportedFromFileID ? File::get()->byID($page->ImportedFromFileID) : null;
        if (!$document || $document instanceof Folder || !$document->canDelete()) {
            return;
        }

        // The published version of the page may still link to the document
        if ($document->isPublished() && !$published) {
            return;
        }

        // It's linked to from some content
        if ($document->BackLinks()->exists()) {
            return;
        }

        // Another page was imported from it
        $class = DataObject::getSchema()->classForField($page::class, 'ImportedFromFileID');
        foreach ([Versioned::DRAFT, Versioned::LIVE] as $stage) {
            $others = Versioned::get_by_stage($class, $stage)
                ->filter('ImportedFromFileID', $document->ID)
                ->exclude('ID', $page->ID);
            if ($others->exists()) {
                return;
            }
        }

        // If the rest of the import fails, the record of the document comes back with the other database changes.
        // Its file wouldn't, so a copy is kept until the import has happened - see undoFileChanges().
        $stream = $document->getStream();
        $path = tempnam(TEMP_PATH, 'documentconverter');
        if (is_resource($stream) && $path && file_put_contents($path, $stream) !== false) {
            $this->discardedAsset = [
                'Path' => $path,
                'Filename' => $document->getFilename(),
                'Hash' => $document->getHash(),
                'Visibility' => $document->getVisibility(),
            ];
        } elseif ($path) {
            unlink($path);
        }
        if (is_resource($stream)) {
            fclose($stream);
        }

        $document->doArchive();
    }

    /**
     * Report a failure in the format expected by the UploadField react component.
     */
    private function errorResponse(string $message): HTTPResponse
    {
        return $this->jsonResponse(['message' => ['type' => 'error', 'value' => $message]], 400);
    }

    private function jsonResponse(array $data, int $status = 200): HTTPResponse
    {
        return HTTPResponse::create(json_encode($data), $status)
            ->addHeader('Content-Type', 'application/json');
    }

    /**
     * Preserves the source file by copying it to a specified folder.
     *
     * @param $tmpfile Temporary file data structure.
     * @param int $chosenFolderID Target folder.
     * @return File|null Stored file, or null if the file isn't valid.
     */
    protected function preserveSourceDocument($tmpfile, $chosenFolderID = null)
    {
        $folder = $chosenFolderID ? Folder::get()->byID($chosenFolderID) : null;
        $file = File::create();
        if (!$this->getUpload()->loadIntoFile($tmpfile, $file, $folder ? $folder->getFilename() : false)) {
            return null;
        }

        $this->storedFiles[] = $file;

        $page = $this->form->getRecord();
        $page->ImportedFromFileID = $file->ID;
        $page->write();

        return $file;
    }

    /**
     * Builds and writes the table of contents for the document.
     *
     * @param bool $publishPage Should the parent page be published.
     * @param File $preservedDocument Set if the link to the original document should be added.
     */
    protected function writeTOC($publishPages = false, $preservedDocument = null)
    {
        $page = $this->form->getRecord();
        $content = '<ul>';

        if ($page) {
            // This includes subpages which are hidden from menus
            $children = $page->AllChildren();
            if ($children->count() > 0) {
                foreach ($children as $child) {
                    // Link with a shortcode, so the link keeps working if the page is moved or renamed
                    $content .= '<li><a href="[sitetree_link,id=' . $child->ID . ']">' .
                        $this->disarmShortcodes(Convert::raw2xml($child->Title)) . '</a></li>';
                }
                $page->Content = $content . '</ul>';
            } else {
                $htmlValue = Injector::inst()->create(HTMLValue::class, $page->Content);
                $node = $htmlValue->getBody()?->firstChild;
                $counts = ['h1' => 0, 'h2' => 0];
                while ($node) {
                    if ($node instanceof DOMElement && isset($counts[$node->tagName])) {
                        $number = ++$counts[$node->tagName];
                        // Links in the content may already lead to the heading by the id it has
                        if ($node->getAttribute('id') === '') {
                            $node->setAttribute('id', $node->tagName . '.' . $number);
                        }
                        $content .= ($node->tagName === 'h2' ? '<li class="menu-h2">' : '<li>') .
                            '<a href="#' . Convert::raw2att($node->getAttribute('id')) . '">' .
                            Convert::raw2xml($this->getHeadingText($node)) .
                            '</a></li>';
                    }
                    $node = $node->nextSibling;
                }
                $page->Content = $content . '</ul>' . $htmlValue->getContent();
            }

            // Add in the link to the original document, if provided. The shortcode means the document is
            // published along with the page - a link to the draft file wouldn't work for the public.
            if ($preservedDocument) {
                $page->Content = '<p><a href="[file_link,id=' .
                    $preservedDocument->ID .
                    ']" title="download original document">download original document (' .
                    Convert::raw2xml($preservedDocument->getSize()) .
                    ')</a></p>' .
                    $page->Content;
            }

            // Store the result
            $page->write();
            if ($publishPages) {
                $page->publishRecursive();
            }
        }
    }

    /**
     * Get the text of a heading on a single line, without any images which have been imported from it.
     */
    private function getHeadingText(DOMElement $heading): string
    {
        $heading = $heading->cloneNode(true);
        // The numbers which refer to notes aren't part of what the heading says
        foreach (iterator_to_array($heading->getElementsByTagName('a')) as $link) {
            if (preg_match(ImportField::NOTE_ID, ltrim($link->getAttribute('href'), '#'))) {
                $link->remove();
            }
        }
        $text = str_replace(array_keys($this->shortcodes), ' ', $heading->textContent);
        return trim(preg_replace(['/\[image [^\]]*\]/u', '/\s+/u'], ' ', $text));
    }

    /**
     * Get what's stored as the content of a page. The only shortcodes in it are those which the import has made.
     */
    private function getPageContent(DOMDocument $doc, DOMElement $body): string
    {
        return strtr($this->disarmShortcodes($this->getBodyText($doc, $body)), $this->shortcodes);
    }

    /**
     * Make sure that text from a document which looks like a shortcode stays text, as it could otherwise have the
     * website request an address, or show a file, which someone else chose.
     *
     * An invisible character (a word joiner) goes between the bracket and the name. Doubling the brackets is the
     * usual way to escape a shortcode, but opening a page in the CMS takes that away from pictures and embedded media.
     *
     * @param string $html All of the HTML, as a shortcode can be made up of several pieces of text.
     */
    private function disarmShortcodes(string $html): string
    {
        $names = ShortcodeParser::get_active()->getRegisteredShortcodes()
            + ShortcodeParser::get('default')->getRegisteredShortcodes()
            // What the CMS uses on the content of a page which is opened
            + ShortcodeParser::get('regenerator')->getRegisteredShortcodes();
        if (!$names) {
            return $html;
        }
        $names = implode('|', array_map(fn ($name) => preg_quote((string)$name, '~'), array_keys($names)));
        return preg_replace("~\\[(?=/?(?:$names)(?!\\w))~", "[\u{2060}", $html);
    }

    protected function getBodyText($doc, $node)
    {
        // Build a new doc
        $htmldoc = new DOMDocument();
        // Create the html element
        $html = $htmldoc->createElement('html');
        $htmldoc->appendChild($html);
        // Append the body node
        $html->appendChild($htmldoc->importNode($node, true));

        // Get the text as html, remove the entry and exit root tags and return
        $text = $htmldoc->saveHTML();
        $text = preg_replace('/^.*<body>/', '', $text ?? '');
        $text = preg_replace('/<\/body>.*$/', '', $text ?? '');

        return $text;
    }

    /**
     * Used only when writing the document that has been split by headers.
     * Can write both to the chapter pages as well as the master page.
     *
     * @param string $subtitle Title of the chapter - if missing, it will write to the master page.
     * @param $subdoc
     * @param $subnode
     * @param int $sort Order of the chapter page.
     * @param $publishPages Whether to publish the resulting child/master pages.
     */
    protected function writeContent($subtitle, $subdoc, $subnode, $sort = null, $publishPages = false)
    {
        $record = $this->form->getRecord();

        if ($subtitle) {
            // Write the chapter page to a subpage.
            // Reuse an existing page, unless it was written for an earlier section with the same title.
            $pages = Page::get()->filter(['Title' => $subtitle, 'ParentID' => $record->ID])->sort('Sort');
            if ($this->writtenChildIDs) {
                $pages = $pages->exclude('ID', $this->writtenChildIDs);
            }
            $page = $pages->first();
            if (!$page) {
                $page = Page::create();
                $page->ParentID = $record->ID;
                $page->Title = $subtitle;
            }

            unset($this->unusedChildren[$page->ID]);

            if ($sort) {
                $page->Sort = $sort;
            }
            $page->Content = $this->getPageContent($subdoc, $subnode);
            $page->write();
            $this->writtenChildIDs[] = $page->ID;
            if ($publishPages) {
                $page->publishRecursive();
            }
        } else {
            // Write to the master page.
            $record->Content = $this->getPageContent($subdoc, $subnode);
            $record->write();

            if ($publishPages) {
                $record->publishRecursive();
            }
        }
    }

    /**
     * Imports a document at a certain path onto the current page and writes it.
     * CAUTION: Overwrites any existing content on the page!
     *
     * @param array $tmpFile Array as received from PHP's POST upload.
     * @param bool $splitHeader Heading level to split by.
     * @param bool $publishPages Whether the underlying pages should be published after import.
     * @param int $chosenFolderID ID of the working folder - here the converted file and images will be stored.
     */
    public function importFromPOST($tmpFile, $splitHeader = false, $publishPages = false, $chosenFolderID = null)
    {

        $fileDescriptor = [
            'name' => $tmpFile['name'],
            'path' => $tmpFile['tmp_name'],
            'mimeType' => $tmpFile['type'] ?? ''
        ];

        $sourcePage = $this->form->getRecord();
        $importerClass = $this->config()->get('importer_class');
        $importer = Injector::inst()->create($importerClass, $fileDescriptor, $chosenFolderID);
        $content = $importer->import();

        if (is_array($content) && isset($content['error'])) {
            $importer->cleanup();
            return $content;
        }

        $emptyError = ['error' => _t(
            ServiceConnector::class . '.PROCESSFAILED',
            'Could not process document, please double-check you uploaded a .doc or .docx format.',
            'Document Converter processes Word documents into HTML.'
        )];

        // Clean up with tidy (requires tidy module)
        $tidy = new Tidy();
        $tidy->parseString($content, ['output-xhtml' => true], 'utf8');
        $tidy->cleanRepair();

        $fragment = [];
        foreach ($tidy->body()?->child ?? [] as $child) {
            $fragment[] = $child->value;
        }

        $htmlValue = Injector::inst()->create(HTMLValue::class, implode("\n", $fragment));

        if (trim(implode('', $fragment)) === '') {
            $importer->cleanup();
            return $emptyError;
        }

        $this->keepBookmarks($htmlValue);

        // Sanitise
        $config = $this->getSanitiserConfig();
        $santiser = Injector::inst()->create(HTMLEditorSanitiser::class, $this->getImportConfig($config));
        $santiser->sanitise($htmlValue);

        // Load in the HTML
        $doc = $htmlValue->getDocument();
        $xpath = new DOMXPath($doc);

        try {
            $this->importImages($doc, $xpath, $importer->getOutputDir(), (int)$chosenFolderID);
        } finally {
            $importer->cleanup();
        }
        $this->removePlainAnchors($xpath);

        $remove_rules = [
            // Change any headers that contain font tags (other than font face tags) into p elements
            '//h1[.//font[not(@face)]]' => 'p',
            // Remove any font tags
            '//font'
        ];

        foreach ($remove_rules as $rule => $parenttag) {
            if (is_numeric($rule)) {
                $rule = $parenttag;
                $parenttag = null;
            }

            $nodes = [];
            foreach ($xpath->query($rule) as $node) {
                $nodes[] = $node;
            }

            foreach ($nodes as $node) {
                $parent = $node->parentNode;

                if ($parenttag) {
                    $parent = $doc->createElement($parenttag);
                    $node->nextSibling ?
                        $node->parentNode->insertBefore($parent, $node->nextSibling) :
                        $node->parentNode->appendChild($parent);
                }

                while ($node->firstChild) {
                    $parent->appendChild($node->firstChild);
                }
                $node->parentNode->removeChild($node);
            }
        }

        // Strip style, class, lang attributes.
        $els = $doc->getElementsByTagName('*');
        for ($i = 0; $i < $els->length; $i++) {
            $el = $els->item($i);
            $el->removeAttribute('class');
            $el->removeAttribute('style');
            $el->removeAttribute('lang');
        }

        $els = $doc->getElementsByTagName('*');

        $headingXPath = [
            'self::h1',
            'self::h2',
            'self::h3',
            'self::h4',
            'self::h5',
            'self::h6',
        ];
        $this->keepListNumbering($xpath, $config->getElementRuleSet());
        $this->keepStrikethrough($xpath, $config->getElementRuleSet());
        $this->keepCaptions($xpath, $config->getElementRuleSet());

        // Remove a bunch of unwanted elements
        $clean = [
            // Empty paragraphs
            '//p[not(descendant-or-self::text() | descendant-or-self::img)]',
            // Empty headers
            '//*[' . implode(' | ', $headingXPath) . '][not(descendant-or-self::text() | descendant-or-self::img)]',
        ];

        foreach ($clean as $query) {
            // First get all the nodes. Need to build array, as they'll disappear from the
            // nodelist while we're deleteing them, causing the indexing to screw up.
            $nodes = [];
            foreach ($xpath->query($query) as $node) {
                $nodes[] = $node;
            }

            // Then remove them all
            foreach ($nodes as $node) {
                if ($node->parentNode) {
                    $targets = iterator_to_array($xpath->query('.//a[@id or @name]', $node));
                    $next = $xpath->query('following::*[' . ImportField::TEXT_BLOCK . '][1]', $node)->item(0);
                    if ($targets && !$this->moveLinkTargets($targets, $next)) {
                        // There's nowhere else for links to lead to
                        continue;
                    }
                    $node->parentNode->removeChild($node);
                }
            }
        }

        // Now split the document into portions by H1
        $body = $doc->getElementsByTagName('body')->item(0);

        if (!$body || (trim($body->textContent) === '' && !$xpath->query('.//img', $body)->length)) {
            return $emptyError;
        }

        $this->writtenChildIDs = [];
        $this->unusedChildren = [];
        // All of the subpages are replaced, including those which are hidden from menus
        foreach ($sourcePage->AllChildren() as $child) {
            $this->unusedChildren[$child->ID] = $child;
        }

        if ($splitHeader == 1 || $splitHeader == 2) {
            $sort = 1;
            $titleLength = Page::singleton()->dbObject('Title')->getSize();
            // The first section belongs to the main page. Write it even if it's empty, to replace old content.
            foreach ($this->splitIntoSections($xpath, $body, (int)$splitHeader) as $section) {
                $this->keepListNumbering(new DOMXPath($section['doc']), $config->getElementRuleSet());
                $subtitle = $section['title'] === null ? null : mb_substr($section['title'], 0, $titleLength);
                $this->writeContent($subtitle, $section['doc'], $section['body'], $sort, $publishPages);
                $sort++;
            }
        } else {
            $this->writeContent(null, $doc, $body, null, $publishPages);
        }

        foreach ($this->unusedChildren as $child) {
            if ($child->canDelete()) {
                $child->doArchive();
            }
        }

        $sourcePage->write();
    }

    /**
     * Split a document at each heading of a level. The headings become the titles of the sections, and what's in front
     * of the first one is a section without a title.
     *
     * Each section ends up on a page of its own. Notes move to the first section which refers to them, and links to
     * something in another section are removed.
     *
     * @return array[] The "title" of each section, and the "doc" and "body" with its content.
     */
    private function splitIntoSections(DOMXPath $xpath, DOMElement $body, int $level): array
    {
        $notes = $this->takeNotes($xpath, $body);
        $sections = [$this->createSection(null)];
        foreach (iterator_to_array($body->childNodes) as $node) {
            // Headings without any text can't be used as a page title, so are treated as content
            $title = $node instanceof DOMElement && $node->tagName === 'h' . $level
                ? $this->getHeadingText($node)
                : '';
            if ($title !== '') {
                $sections[] = $this->createSection($title, $node);
            } else {
                $section = end($sections);
                $section['body']->appendChild($section['doc']->importNode($node, true));
            }
        }

        $this->placeNotes($sections, $notes);

        // Everything in the document which a link can lead to
        $targets = [];
        foreach ($xpath->query('//*[@id] | //a[@name]') as $target) {
            $targets[$target->getAttribute('id')] = $targets[$target->getAttribute('name')] = true;
        }
        foreach ($notes as $note) {
            foreach ($xpath->query('descendant-or-self::*[@id]', $note) as $target) {
                $targets[$target->getAttribute('id')] = true;
            }
        }
        foreach ($sections as $section) {
            $this->keepHeadingTargets($section);
            $this->removeLinksToOtherSections($section, $targets);
        }
        return $sections;
    }

    /**
     * @param DOMElement|null $heading The heading which the section starts with. It isn't part of the content.
     */
    private function createSection(?string $title, ?DOMElement $heading = null): array
    {
        $doc = new DOMDocument();
        $body = $doc->appendChild($doc->createElement('body'));
        return ['title' => $title, 'heading' => $heading, 'doc' => $doc, 'body' => $body];
    }

    /**
     * Take the list of footnotes and endnotes off the end of a document, along with the heading in front of it.
     *
     * @return DOMElement[] The notes, keyed by their number.
     */
    private function takeNotes(DOMXPath $xpath, DOMElement $body): array
    {
        // Pandoc puts the list in an element of its own, which is still there if the editor allows it
        $wrapper = $xpath->query('*[last()][self::aside or self::section or self::div]', $body)->item(0);
        $list = $xpath->query('*[last()][self::ol]', $wrapper ?? $body)->item(0);
        $first = $list ? $xpath->query('*[1]', $list)->item(0) : null;
        if (!$first || !preg_match(ImportField::NOTE_ID, $first->getAttribute('id'))) {
            return [];
        }
        $heading = $xpath->query('preceding-sibling::*[1][self::h2]', $list)->item(0);
        if ($heading && preg_match('/^(Footnotes|Endnotes|Footnotes and endnotes)$/', trim($heading->textContent))) {
            $heading->remove();
        }
        $line = $xpath->query('preceding-sibling::*[1][self::hr]', $list)->item(0);
        $line?->remove();
        $notes = [];
        $number = (int)($list->getAttribute('start') ?: 1);
        foreach (iterator_to_array($xpath->query('li', $list)) as $note) {
            $notes[$number++] = $note;
        }
        $list->remove();
        if ($wrapper && trim($wrapper->textContent) === '' && !$wrapper->getElementsByTagName('*')->length) {
            $wrapper->remove();
        }
        return $notes;
    }

    /**
     * Put each note at the end of the first section which refers to it, with the number it had. Those which nothing
     * refers to go to the last section.
     *
     * @param DOMElement[] $notes
     */
    private function placeNotes(array $sections, array $notes): void
    {
        // The first section which has a link to each place
        $home = [];
        foreach ($sections as $index => $section) {
            foreach ([$section['heading'], $section['body']] as $element) {
                foreach ($element?->getElementsByTagName('a') ?? [] as $link) {
                    $home[$link->getAttribute('href')] ??= $index;
                }
            }
        }

        $placed = [];
        foreach ($notes as $number => $note) {
            $index = $home['#' . $note->getAttribute('id')] ?? null;
            if ($index === null) {
                $index = array_key_last($sections);
                $this->unplacedNotes++;
            }
            $placed[$index][$number] = $note;
        }

        foreach ($placed as $index => $sectionNotes) {
            ['doc' => $doc, 'body' => $body, 'heading' => $heading] = $sections[$index];
            // One level below the heading of the section
            $heading ??= (new DOMXPath($doc))
                ->query('//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]')->item(0);
            $level = $heading instanceof DOMElement ? (int)substr($heading->tagName, 1) : 1;
            $ids = implode(' ', array_map(fn ($note) => $note->getAttribute('id'), $sectionNotes));
            $text = !str_contains($ids, 'endnote-')
                ? 'Footnotes'
                : (str_contains($ids, 'footnote-') ? 'Footnotes and endnotes' : 'Endnotes');
            $body->appendChild($doc->createElement('h' . min(6, $level + 1), $text));

            $list = null;
            $last = null;
            foreach ($sectionNotes as $number => $note) {
                // Another list is needed when a number is left out
                if ($number - 1 !== $last) {
                    $list = $body->appendChild($doc->createElement('ol'));
                    $list->setAttribute('start', (string)$number);
                }
                $list->appendChild($doc->importNode($note, true));
                $last = $number;
            }
        }
    }

    /**
     * The heading of a section becomes the title of its page. Keep what the links of the section lead to in it, by
     * putting anchors at the start of the content.
     */
    private function keepHeadingTargets(array $section): void
    {
        if (!$section['heading']) {
            return;
        }
        $xpath = new DOMXPath($section['doc']);
        $targets = [];
        $heading = (new DOMXPath($section['heading']->ownerDocument))
            ->query('descendant-or-self::*[@id or @name]', $section['heading']);
        foreach ($heading as $element) {
            foreach (array_unique([$element->getAttribute('id'), $element->getAttribute('name')]) as $id) {
                if ($id !== '' && $this->hasLinkTo($xpath, $id)) {
                    $targets[] = $target = $section['doc']->createElement('a');
                    $target->setAttribute('id', $id);
                }
            }
        }
        $block = $xpath->query('descendant::*[' . ImportField::TEXT_BLOCK . '][1]', $section['body'])->item(0);
        $this->moveLinkTargets($targets, $block);
    }

    private function hasLinkTo(DOMXPath $xpath, string $id): bool
    {
        foreach ($xpath->query('//a[starts-with(@href, "#")]') as $link) {
            if ($link->getAttribute('href') === '#' . $id) {
                return true;
            }
        }
        return false;
    }

    /**
     * Remove the links which lead to something that's now on another page. Their text is kept.
     *
     * @param array $targets Everything in the document which a link can lead to, as the keys.
     */
    private function removeLinksToOtherSections(array $section, array $targets): void
    {
        $xpath = new DOMXPath($section['doc']);
        $own = [];
        foreach ($xpath->query('//*[@id] | //a[@name]') as $target) {
            $own[$target->getAttribute('id')] = $own[$target->getAttribute('name')] = true;
        }
        foreach (iterator_to_array($xpath->query('//a[starts-with(@href, "#")]')) as $link) {
            $id = substr($link->getAttribute('href'), 1);
            if ($id === '' || isset($own[$id])) {
                continue;
            }
            // A link which didn't lead anywhere in the document either is left as it was, unless it's the way back from
            // a note which nothing refers to
            $notes = array_filter(
                iterator_to_array($xpath->query('ancestor::li[@id]', $link)),
                fn ($item) => preg_match(ImportField::NOTE_ID, $item->getAttribute('id'))
            );
            if (isset($targets[$id]) || $notes) {
                $this->removeLink($link);
                $this->removedLinks++;
            }
        }
    }

    /**
     * Get the HTML editor config which decides which elements and attributes are kept.
     */
    private function getSanitiserConfig(): HTMLEditorConfig
    {
        $config = HTMLEditorConfig::get_active();
        if ($config->getElementRuleSet()->getElementRules()) {
            return $config;
        }

        // The editor doesn't say what it allows (e.g. a plain textarea is being used, as there's no WYSIWYG module).
        // Sanitising with that would remove every element, leaving the text without any headings or images.
        $ruleSet = new HTMLEditorRuleSet();
        foreach (static::config()->get('fallback_valid_elements') as $element => $attributes) {
            if ($attributes === false || $attributes === null) {
                continue;
            }
            $rule = new HTMLEditorElementRule($element);
            foreach ((array)$attributes as $attribute) {
                $rule->addAttributeRule(new HTMLEditorAttributeRule($attribute));
            }
            $ruleSet->addElementRule($rule);
        }
        return (new TextAreaConfig())->setElementRuleSet($ruleSet);
    }

    /**
     * Get the rules an import is sanitised with: those of the editor, and what's needed from a document to give it
     * the form which the editor allows. The rules of the editor itself stay as they are.
     */
    private function getImportConfig(HTMLEditorConfig $config): HTMLEditorConfig
    {
        $editorRules = $config->getElementRuleSet();
        $ruleSet = new HTMLEditorRuleSet();
        foreach ($editorRules->getGlobalRule()->getAttributeRules() as $attributeRule) {
            $ruleSet->getGlobalRule()->addAttributeRule($attributeRule);
        }
        foreach ($editorRules->getElementRules() as $rule) {
            // Rules belong to one set, and aren't shared with it
            $rule = clone $rule;
            if ($rule->getName() === 'ol') {
                // See keepListNumbering()
                $rule->addAttributeRule(new HTMLEditorAttributeRule('start'));
                $rule->addAttributeRule(new HTMLEditorAttributeRule('type'));
            }
            $ruleSet->addElementRule($rule);
        }
        foreach ($editorRules->getElementSubstitutionRules() as $from => $to) {
            $ruleSet->addElementSubstitutionRule($from, $to);
        }
        // See keepStrikethrough() and keepCaptions()
        foreach (['s', 'strike', 'del', 'figure', 'figcaption'] as $name) {
            if (!$ruleSet->getRuleForElement($name)) {
                $rule = new HTMLEditorElementRule($name);
                $rule->addAttributeRule(new HTMLEditorAttributeRule('id'));
                $ruleSet->addElementRule($rule);
            }
        }
        return (new TextAreaConfig())->setElementRuleSet($ruleSet);
    }

    /**
     * Whether the rules of an editor allow an attribute on an element.
     */
    private function isAttributeAllowed(HTMLEditorRuleSet $rules, string $element, string $attribute): bool
    {
        return (bool)$rules->getRuleForElement($element)?->isAttributeAllowed(new DOMAttr($attribute, 'x'));
    }

    /**
     * Keep the number which lists start at, and whether they have numbers or letters.
     *
     * Editors often don't allow the attributes for that, and remove them the next time the page is saved. If so, the
     * lists are also given styles with the same effect, which stay. The first number is a style of the first item, as
     * browsers ignore it for the list.
     */
    private function keepListNumbering(DOMXPath $xpath, HTMLEditorRuleSet $rules): void
    {
        foreach (iterator_to_array($xpath->query('//ol')) as $list) {
            $start = $list->getAttribute('start');
            if (!preg_match('/^-?\d{1,9}$/', $start) || (int)$start === 1) {
                $list->removeAttribute('start');
            } elseif (!$this->isAttributeAllowed($rules, 'ol', 'start')
                && $this->isAttributeAllowed($rules, 'li', 'style')
            ) {
                $item = $xpath->query('li[1]', $list)->item(0);
                $item?->setAttribute('style', 'counter-set: list-item ' . (int)$start . ';');
            }

            $style = ImportField::LIST_STYLES[$list->getAttribute('type')] ?? null;
            if (!$style) {
                $list->removeAttribute('type');
            } elseif (!$this->isAttributeAllowed($rules, 'ol', 'type')
                && $this->isAttributeAllowed($rules, 'ol', 'style')
            ) {
                $list->setAttribute('style', 'list-style-type: ' . $style . ';');
            }
        }
    }

    /**
     * Keep text which has a line through it.
     *
     * TinyMCE changes "strike" to "s" when it loads a page. Unless its rules allow that element, which they don't by
     * default, the line is gone when the page is saved. It leaves a style alone, so that's used if there's no "s".
     */
    private function keepStrikethrough(DOMXPath $xpath, HTMLEditorRuleSet $rules): void
    {
        foreach (iterator_to_array($xpath->query('//s | //strike | //del')) as $text) {
            if ($rules->getRuleForElement('s')) {
                $name = 's';
            } elseif ($this->isAttributeAllowed($rules, 'span', 'style')) {
                $name = 'span';
            } else {
                $name = $rules->getRuleForElement('strike') ? 'strike' : null;
            }
            // Deleted text is something of its own, if the editor knows about it
            if ($text->tagName === $name || ($text->tagName === 'del' && $rules->getRuleForElement('del'))) {
                continue;
            }
            $replacement = $name
                ? $text->ownerDocument->createElement($name)
                : $text->ownerDocument->createDocumentFragment();
            if ($name === 'span') {
                $replacement->setAttribute('style', 'text-decoration: line-through;');
            }
            while ($text->firstChild) {
                $replacement->appendChild($text->firstChild);
            }
            // An empty fragment can't replace anything
            $replacement->firstChild ? $text->replaceWith($replacement) : $text->remove();
        }
    }

    /**
     * Turn pictures with a caption into a paragraph for each, unless the editor allows figures.
     */
    private function keepCaptions(DOMXPath $xpath, HTMLEditorRuleSet $rules): void
    {
        if ($rules->getRuleForElement('figure') && $rules->getRuleForElement('figcaption')) {
            return;
        }
        foreach (iterator_to_array($xpath->query('//figcaption')) as $caption) {
            $this->replaceWithParagraphs($caption);
        }
        // The innermost ones first
        foreach (array_reverse(iterator_to_array($xpath->query('//figure'))) as $figure) {
            $this->replaceWithParagraphs($figure);
        }
    }

    /**
     * Replace an element with what's in it. Text and pictures which aren't in a paragraph or another block are put
     * into a paragraph. Links to the element lead to the first of the blocks.
     */
    private function replaceWithParagraphs(DOMElement $element): void
    {
        $blocks = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'dl', 'table', 'blockquote', 'pre', 'hr', 'div',
            'figure', 'figcaption', 'address'];
        $first = null;
        $paragraph = null;
        foreach (iterator_to_array($element->childNodes) as $node) {
            if ($node instanceof DOMElement && in_array($node->tagName, $blocks)) {
                $paragraph = null;
                $element->parentNode->insertBefore($node, $element);
                $first ??= $node;
                continue;
            }
            if (!$paragraph) {
                if (trim($node->textContent) === '' && !$node instanceof DOMElement) {
                    continue;
                }
                $paragraph = $element->ownerDocument->createElement('p');
                $element->parentNode->insertBefore($paragraph, $element);
                $first ??= $paragraph;
            }
            $paragraph->appendChild($node);
        }
        $id = $element->getAttribute('id');
        if ($first && $id !== '') {
            if ($first->getAttribute('id') === '') {
                $first->setAttribute('id', $id);
            } elseif (preg_match('/^(p|h[1-6])$/', $first->tagName)) {
                $target = $element->ownerDocument->createElement('a');
                $target->setAttribute('id', $id);
                $first->insertBefore($target, $first->firstChild);
            }
        }
        $element->remove();
    }

    /**
     * Turn the spans which links lead to into anchors, as editors often remove a span which is empty or has no style.
     * Pandoc makes one of each bookmark. What's in the span is kept.
     */
    private function keepBookmarks(HTMLValue $htmlValue): void
    {
        $xpath = new DOMXPath($htmlValue->getDocument());
        foreach (iterator_to_array($xpath->query('//span[@id]')) as $span) {
            $id = $span->getAttribute('id');
            $span->removeAttribute('id');
            if ($id === '') {
                continue;
            }
            $anchor = $span->ownerDocument->createElement('a');
            $anchor->setAttribute('id', $id);
            // An anchor can't be inside a link, so it goes in front of it
            $before = $xpath->query('ancestor::a[last()]', $span)->item(0) ?? $span;
            $before->parentNode->insertBefore($anchor, $before);
        }
    }

    /**
     * Remove anchors which don't lead anywhere, and which no link can lead to. What's in them is kept.
     */
    private function removePlainAnchors(DOMXPath $xpath): void
    {
        foreach (iterator_to_array($xpath->query('//a[not(@href)]')) as $anchor) {
            $this->removeLink($anchor);
        }
    }

    /**
     * Take the address off a link. All that's kept is its text, unless other links can lead to it.
     */
    private function removeLink(DOMElement $link): void
    {
        $link->removeAttribute('href');
        if ($link->getAttribute('id') !== '' || $link->getAttribute('name') !== '') {
            return;
        }
        while ($link->firstChild) {
            $link->parentNode->insertBefore($link->firstChild, $link);
        }
        $link->parentNode->removeChild($link);
    }

    /**
     * Move anchors which links lead to to the start of another element, as what they're in is going to be removed.
     *
     * @param DOMElement[] $targets
     * @return bool False if there's nothing to move them to.
     */
    private function moveLinkTargets(array $targets, ?DOMElement $to): bool
    {
        foreach (array_reverse($targets) as $target) {
            $to?->insertBefore($target, $to->firstChild);
        }
        return $to !== null;
    }

    /**
     * Store the images extracted alongside the document as Image records, and replace the
     * matching img elements with what stands in for their image shortcodes, see $shortcodes.
     */
    private function importImages(DOMDocument $doc, DOMXPath $xpath, ?string $outputDir, int $chosenFolderID): void
    {
        $outputDir = $outputDir ? realpath($outputDir) : false;
        if (!$outputDir) {
            return;
        }

        $folder = $chosenFolderID ? Folder::get()->byID($chosenFolderID) : null;
        foreach (iterator_to_array($xpath->query('//img')) as $img) {
            $src = $img->getAttribute('src');
            // Leave images which aren't part of the document, e.g. https://example.com/image.png
            if (preg_match('#^([a-z][a-z0-9+.-]*:|//)#i', $src)) {
                continue;
            }

            $path = realpath($outputDir . '/' . rawurldecode($src));
            $extension = strtolower(pathinfo((string)$path, PATHINFO_EXTENSION));
            // The src comes from the document, so make sure it can't be used to reach any other files.
            if (!$path
                || !is_file($path)
                || !str_starts_with($path, $outputDir . DIRECTORY_SEPARATOR)
                || File::get_app_category($extension) !== 'image'
                || !in_array($extension, File::getAllowedExtensions())
            ) {
                // It can't be stored, so would only show as a broken image
                $img->parentNode->removeChild($img);
                continue;
            }

            // Reuse the image if the same one has been imported before
            $image = Image::get()->filter([
                'ParentID' => $folder ? $folder->ID : 0,
                'FileHash' => sha1_file($path),
            ])->first();
            if (!$image) {
                $image = Image::create();
                $image->setFromLocalFile(
                    $path,
                    ($folder ? $folder->getFilename() : '') . basename($path),
                    null,
                    null,
                    ['conflict' => AssetStore::CONFLICT_RENAME]
                );
                $image->write();
                $this->storedFiles[] = $image;
            }

            $shortcode = sprintf('[image src="%s" id="%d"', $image->getURL(), $image->ID);
            foreach (['width', 'height', 'alt', 'title'] as $name) {
                // Remove characters which would break the shortcode
                $value = str_replace(['"', '[', ']'], '', $img->getAttribute($name));
                if ($value !== '') {
                    $shortcode .= sprintf(' %s="%s"', $name, $value);
                }
            }
            // Can't be guessed, so a document can't contain it
            $placeholder = 'picture' . bin2hex(random_bytes(16)) . 'x';
            $this->shortcodes[$placeholder] = $shortcode . ']';
            $img->parentNode->replaceChild($doc->createTextNode($placeholder), $img);
        }
    }
}
