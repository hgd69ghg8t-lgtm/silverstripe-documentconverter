<?php

namespace SilverStripe\DocumentConverter;

use SilverStripe\Assets\File;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;

/**
 * @method File ImportedFromFile()
 */
class PageExtension extends Extension
{

    private static $has_one = [
        'ImportedFromFile' => File::class
    ];

    protected function updateCMSFields(FieldList $fields)
    {
        /*
        // Currently the ToggleCompositeField plays badly with TreeDropdownField formatting.
        // Could be switched back in the future, if this is fixed.
        $fields->addFieldToTab('Root.Main',
            ToggleCompositeField::create('Import', 'Import', [
                SettingsField::create()
            ])->setHeadingLevel(4)
        );
         */
        // Remove the scaffolded has_one field, as SettingsField includes its own field with the same name
        $fields->removeByName('ImportedFromFile');
        $fields->findOrMakeTab(
            'Root.Import',
            _t(__CLASS__ . '.ImportTab', 'Import')
        );
        $fields->addFieldToTab('Root.Import', SettingsField::create());
    }
}
