---
title: Document Converter
summary: Quickly populate your website from your existing document resources.
---

# Document Converter

The Document Converter module enables users to import a tree structure of pages, from sections and headings in a Microsoft Word document. It is ideal for when you want to quickly populate your website from your existing document resources.

## Usage

Whether the document converter options will appear on your website it depends on how it has been set up. For this manual we will assume the conversion has been allowed globally.

Please note that the import process will replace the content of the page your are importing to, and it will archive any existing children which aren't replaced by the import, including those which are hidden from menus, unless you don't have permission to delete them. It will still be possible to get the content back from the version history of the CMS, but it's good to keep that in mind.

![Document converter import tab interface](_images/interface.png)

Documents need to be in the `.doc` or `.docx` format, unless your website has been set up to allow others.

If you upload the document straight away the simplest scenario will be executed:

 * The content of the main page will be replaced by the imported markup
 * The original document will be removed afterwards
 * The page will remain in draft mode for you to preview the output
 * All images that came with the document will be stored in the top level directory of the *Files* section of the CMS

The interface will allow you to fine tune your import options. Set up the options before choosing the file to import. Once you choose it, you'll be asked to confirm the import, with a reminder of what it will replace. Nothing is changed if you cancel. The options are, from top to bottom:

* *Split document into pages*: scans the document looking for level 1 or level 2 headings and
  puts each subsection into separate child page. It will cause the conversion process to
  replace the existing children pages completely. The initial part of the document until the
  first header occurrence will be added to the main page instead. Footnotes and endnotes move to the page which
  refers to them. A link to a place which ends up on another page is removed, and its text is kept: you'll be told
  how many there were.
* *Keep the original document*: prevents the removal of the uploaded document. The document will become
  available in the *Files* section of the CMS, and the *Import* tab will show which document the page was
  last imported from. Also, if the TOC has been enabled, the link will be automatically added to the main page,
  and the document will be published along with the page. Only the document from the latest import is kept:
  the previous one is archived, unless something else on the website still uses it.
* *Choose a folder to save this file*: asset directory to be used for storing the original document and the
  image files that came along with the document.
* *Replace this page with a Table of Contents*: will generate the Table of Contents and replace the main page
  content with it. Caution: this can remove some of the document content that would otherwise be added here
  (see the *Split document into pages* option above).
* *Publish modified pages*: in addition to performing all other actions it will publish the pages. Reviewing
  the conversion outcome is advised before publishing, so avoid this option unless you are sure what will
  be produced. This has no effect if you don't have permission to publish the page.

Images in formats which can't be used on the web, such as drawings stored as `.emf` or `.wmf`, are left out of the imported content.
