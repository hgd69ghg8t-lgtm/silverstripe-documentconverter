<?php

namespace SilverStripe\DocumentConverter\Tests\Stubs;

use SilverStripe\Core\Extension;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\TestOnly;

/**
 * Makes writing a page fail part of the way through an import.
 */
class FailingWriteExtension extends Extension implements TestOnly
{
    /**
     * A page with this title can't be written.
     */
    public static ?string $failingTitle = null;

    /**
     * If set, only when its content starts with this.
     */
    public static ?string $failingContent = null;

    protected function onBeforeWrite(): void
    {
        $owner = $this->getOwner();
        if (static::$failingTitle === null || $owner->Title !== static::$failingTitle) {
            return;
        }
        if (static::$failingContent === null || str_starts_with((string)$owner->Content, static::$failingContent)) {
            throw new ValidationException('This page cannot be written');
        }
    }
}
