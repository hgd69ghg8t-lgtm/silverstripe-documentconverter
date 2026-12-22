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

/**
 * Get the message which asks for an import to be confirmed. The parts of it come from
 * SilverStripe\DocumentConverter\ImportField, and there aren't any if imports don't need to be confirmed.
 */
const getConfirmation = () => {
  const messages = jQuery('.cms-edit-form input[data-document-import-confirm]').data('documentImportConfirm');
  if (!messages) {
    return null;
  }
  const details = [messages.content];
  // These aren't set if the page doesn't have any subpages
  const subpages = Number(getSetting('SplitHeader').val()) ? messages.subpagesSplit : messages.subpages;
  if (subpages) {
    details.push(subpages);
  }
  if (getSetting('PublishPages').prop('checked')) {
    details.push(messages.publish);
  }
  return `${messages.title}\n\n${details.join(' ')}`;
};

/**
 * Show what the server said about an import which worked, such as how many links had to be removed.
 */
const showNotices = (file) => {
  let notices;
  try {
    notices = JSON.parse(file.xhr.response)[0].notices;
  } catch (error) {
    // The import worked, there's just nothing to add
  }
  (Array.isArray(notices) ? notices : []).forEach((text) => {
    jQuery.noticeAdd({ text, type: 'warning', stay: true });
  });
};

const getQueuedId = (file) => file._queuedId; // eslint-disable-line no-underscore-dangle

const documentImportDropzone = (AssetDropzone) => function DocumentImportDropzone(props) {
  // The IDs given by the dropzone to the files which the user decided not to import
  const cancelled = React.useRef(new Set());

  if (props.name !== FIELD_NAME || !getSetting('SplitHeader').length) {
    return <AssetDropzone {...props} />;
  }

  // The import starts as soon as a file is chosen, and replaces content. Ask before the file is shown or sent.
  const onAddedFile = (details) => {
    const message = getConfirmation();
    // eslint-disable-next-line no-alert
    if (message && !window.confirm(message)) {
      cancelled.current.add(details.queuedId);
      return;
    }
    props.onAddedFile(details);
  };

  const canFileUpload = (file) => !cancelled.current.has(getQueuedId(file))
    && (typeof props.canFileUpload !== 'function' || props.canFileUpload(file));

  // The dropzone reports a file which can't be uploaded as an error. There's nothing to show if it was cancelled.
  const onError = (file, message) => {
    if (!cancelled.current.delete(getQueuedId(file))) {
      props.onError(file, message);
    }
  };

  const onSuccess = (file) => {
    showNotices(file);
    reloadPage();
  };

  return (
    <AssetDropzone
      {...props}
      onAddedFile={onAddedFile}
      canFileUpload={canFileUpload}
      onError={onError}
      updateFormData={updateFormData}
      onSuccess={onSuccess}
    />
  );
};

/**
 * Nothing in the field is saved with the page, so a failed or finished upload isn't a change to the page.
 */
const documentImportUploadField = (UploadField) => function DocumentImportUploadField(props) {
  if (props.name !== FIELD_NAME) {
    return <UploadField {...props} />;
  }
  return <UploadField {...props} onChange={() => {}} />;
};

// The import options aren't saved with the page, so their fields have a "no-change-track" class. The inputs of the
// folder field are rendered by react without it, which meant that choosing a folder marked the page as changed.
jQuery.entwine('ss', ($) => {
  $('.cms-edit-form .field.no-change-track[id$="DocumentConversionSettings-ChosenFolderID_Holder"]').entwine({
    onmatch() {
      this._super();
      const ignoreInputs = () => this.find('input').addClass('no-change-track');
      new window.MutationObserver(ignoreInputs).observe(this[0], { childList: true, subtree: true });
      ignoreInputs();
    },
  });
});

window.document.addEventListener('DOMContentLoaded', () => {
  Injector.transform('document-import', (updater) => {
    updater.component('AssetDropzone', documentImportDropzone, 'DocumentImportDropzone');
    updater.component('UploadField', documentImportUploadField, 'DocumentImportUploadField');
  });
});
