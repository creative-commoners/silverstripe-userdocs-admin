/* global document, window */
import jQuery from 'jquery';
import React from 'react';
import { createRoot } from 'react-dom/client';
import Config from 'lib/Config';
import Loading from 'components/Loading/Loading';
import UserDocsPanel from '../components/UserDocsPanel/UserDocsPanel';
import UserDocsButton from '../components/UserDocsButton/UserDocsButton';
import { closeIfPathChanged, reloadAfterLogin } from '../state/userDocsStore';
import { getSectionSlug } from '../lib/docUrls';

// The button for each form, keyed by the form element.
// jQuery removes the data of an element when the element is replaced, so entwine properties
// can't be used to find the button again when the form is removed.
const buttons = new WeakMap();

// The button for the admin screen when the screen has no record. There is only one at a time.
let sectionButton = null;

/**
 * Render a button in its own element at the end of a header.
 *
 * @param {HTMLElement} header
 * @param {string} slug
 * @param {string} buttonKey
 * @returns {{root: object, holder: HTMLElement}}
 */
function mountButton(header, slug, buttonKey) {
  const holder = document.createElement('div');
  holder.className = 'userdocs-button-holder';
  header.appendChild(holder);
  const root = createRoot(holder);
  root.render(<UserDocsButton slug={slug} buttonKey={buttonKey} />);
  return { root, holder };
}

/**
 * Remove a button that mountButton() added.
 *
 * @param {{root: object, holder: HTMLElement}} button
 */
function unmountButton(button) {
  button.root.unmount();
  button.holder.remove();
}

function removeSectionButton() {
  if (sectionButton) {
    unmountButton(sectionButton);
    sectionButton = null;
  }
}

/**
 * Add, change or remove the button for the admin screen, to match the current screen.
 * Screens with a record get the button for the record instead.
 */
function updateSectionButton() {
  const hasRecordButton = document.querySelector('.cms-edit-form[data-userdocs-slug]') !== null;
  const slug = hasRecordButton
    ? null
    : getSectionSlug(Config.get('sections'), Config.get('baseUrl'), window.location.pathname);
  const header = slug ? document.querySelector('.cms-content .cms-content-header') : null;
  if (sectionButton && sectionButton.header === header && sectionButton.slug === slug) {
    return;
  }
  removeSectionButton();
  if (header) {
    sectionButton = { ...mountButton(header, slug, `section:${slug}`), header, slug };
  }
}

jQuery.entwine('ss', ($) => {
  // The panel is added once for each page load. PJAX loads in the CMS only replace the content
  // inside the container, so the panel can stay mounted while the CMS loads other content.
  $('.cms-container').entwine({
    UserDocsPanelRoot: null,

    onadd() {
      this._super();
      // Render the panel in its own element at the end of the container
      const holder = document.createElement('div');
      holder.className = 'userdocs-panel-holder';
      this[0].appendChild(holder);
      const root = createRoot(holder);
      root.render(<UserDocsPanel />);
      this.setUserDocsPanelRoot(root);
    },

    onremove() {
      const root = this.getUserDocsPanelRoot();
      if (root) {
        root.unmount();
        this.setUserDocsPanelRoot(null);
      }
      this.find('> .userdocs-panel-holder').remove();
      this._super();
    },

    onafterstatechange(e, data) {
      this._super(e, data);
      closeIfPathChanged();
      updateSectionButton();
    },
  });

  // The CMS replaces the content when it loads another screen
  $('.cms-content').entwine({
    onadd() {
      this._super();
      updateSectionButton();
    },

    onremove() {
      if (sectionButton && this[0].contains(sectionButton.holder)) {
        removeSectionButton();
      }
      this._super();
    },
  });

  // The navigation tree shows the same loading overlay as the CMS page tree while it loads
  $('.userdocs-tree-view.loading').entwine({
    UserDocsLoadingRoot: null,

    onmatch() {
      this._super();
      const container = document.createElement('div');
      container.className = 'cms-loading-container';
      this[0].appendChild(container);
      const root = createRoot(container);
      root.render(<Loading />);
      this.setUserDocsLoadingRoot(root);
    },

    onunmatch() {
      // The loaded tree can replace the container, so the root is unmounted even if the container is gone
      const root = this.getUserDocsLoadingRoot();
      if (root) {
        root.unmount();
        this.setUserDocsLoadingRoot(null);
      }
      this.children('.cms-loading-container').remove();
      this._super();
    },
  });

  // The CMS calls this when the user logs in through the login dialog
  $('.leftandmain__login-dialog').entwine({
    reauthenticate(data) {
      this._super(data);
      reloadAfterLogin();
    },
  });

  // Forms for a record that has docs get a button in their header.
  // Entwine calls onmatch and onunmatch again each time other rules start or stop matching the form,
  // for example when the CMS adds the "loading" class. So the button is added and removed only when
  // the form is added to and removed from the page.
  $('.cms-edit-form[data-userdocs-slug]').entwine({
    onadd() {
      this._super();
      // A screen with a record doesn't also get the button for the screen
      removeSectionButton();
      const header = this.getUserDocsHeader();
      if (!header || buttons.has(this[0])) {
        return;
      }
      // The form keeps its ID when it's saved, so the replacement button gets the same key
      const slug = this.attr('data-userdocs-slug');
      buttons.set(this[0], mountButton(header, slug, `${this.attr('id')}:${slug}`));
    },

    onremove() {
      const button = buttons.get(this[0]);
      if (button) {
        unmountButton(button);
        buttons.delete(this[0]);
      }
      this._super();
    },

    /**
     * Get the header that the button goes in, which is the nearest header to the form.
     * Most edit forms have the header inside the form, but the header for pages is outside the form.
     * The page tree also has a header, so only headers in the form or in its ancestors are used.
     *
     * @returns {HTMLElement|null}
     */
    getUserDocsHeader() {
      let element = this[0];
      while (element && !element.classList.contains('cms-container')) {
        const header = Array.from(element.children).find((child) => child.classList.contains('cms-content-header'));
        if (header) {
          return header;
        }
        element = element.parentElement;
      }
      return null;
    },
  });
});
