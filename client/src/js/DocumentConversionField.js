/* global window */
import jQuery from 'jquery';
import React from 'react';
import Injector from 'lib/Injector';

// Name of the ImportField in SilverStripe\DocumentConverter\SettingsField
const FIELD_NAME = 'ImportedFromFile';

const getSetting = (name) => jQuery(`:input[name="DocumentConversionSettings-${name}"]`);

/**
 * Submit the import options along with the document.
 */
const updateFormData = (formData) => {
  ['SplitHeader', 'ChosenFolderID'].forEach((name) => {
    formData.append(name, getSetting(name).val() || 0);
  });
  ['KeepSource', 'PublishPages', 'IncludeTOC'].forEach((name) => {
    formData.append(name, getSetting(name).prop('checked') ? 1 : 0);
  });
};

/**
 * Show the imported content once the document has been converted.
 */
const reloadPage = () => {
  const pageID = jQuery('#Form_EditForm_ID').val();
  const tree = jQuery('.cms-tree');
  if (tree.length) {
    // LeftAndMain.Tree/updateNodesFromServer doesn't handle children being added or removed
    const refreshChildren = () => tree.jstree('refresh', jQuery(`#record-${pageID}`));
    // Update the page itself first, e.g. it's no longer "Modified" if the import published it
    const updating = tree.entwine('ss.tree').updateNodesFromServer([pageID]);
    if (updating) {
      updating.then(refreshChildren);
    } else {
      refreshChildren();
    }
  }

  // Then reload the page, suppressing change warnings. Ideally this should wait till tree refresh done.
  jQuery('.cms-edit-form').removeClass('changed');
  jQuery('.cms-container').entwine('.ss').loadPanel(window.location.href, '', {}, true);
};

const documentImportDropzone = (AssetDropzone) => function DocumentImportDropzone(props) {
  if (props.name !== FIELD_NAME || !getSetting('SplitHeader').length) {
    return <AssetDropzone {...props} />;
  }
  return <AssetDropzone {...props} updateFormData={updateFormData} onSuccess={reloadPage} />;
};

window.document.addEventListener('DOMContentLoaded', () => {
  Injector.transform('document-import', (updater) => {
    updater.component('AssetDropzone', documentImportDropzone, 'DocumentImportDropzone');
  });
});
