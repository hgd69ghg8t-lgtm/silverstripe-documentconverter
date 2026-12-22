<?php

namespace SilverStripe\DocumentConverter\Tests;

use SilverStripe\Assets\File;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\DocumentConverter\ImportField;
use SilverStripe\DocumentConverter\PageExtension;
use SilverStripe\DocumentConverter\SettingsField;

class PageExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $required_extensions = [
        SiteTree::class => [PageExtension::class]
    ];

    public function testFieldListHasDocumentImportField()
    {
        $siteTree = new SiteTree;
        $fields = $siteTree->getCMSFields();
        $this->assertInstanceOf(
            SettingsField::class,
            $fields->fieldByName('Root.Import')->Fields()->First()
        );
    }

    public function testKeptDocumentIsShown()
    {
        $page = new SiteTree();
        $this->assertNull($page->getCMSFields()->fieldByName('Root.Import.ImportedFromFileInfo'));

        $document = File::create(['Name' => 'report.docx']);
        $document->write();
        $page->ImportedFromFileID = $document->ID;
        $info = $page->getCMSFields()->fieldByName('Root.Import.ImportedFromFileInfo');
        $this->assertStringContainsString('>report.docx</a>', $info->getContent());
    }

    public function testImportedFromFileFieldIsNotDuplicated()
    {
        // Throws an exception if there are fields with duplicate names
        $fields = (new SiteTree)->getCMSFields()->dataFields();
        $this->assertInstanceOf(ImportField::class, $fields['ImportedFromFile']);
    }
}
