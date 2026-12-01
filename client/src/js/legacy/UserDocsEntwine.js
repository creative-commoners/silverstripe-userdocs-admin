/* global document */
import jQuery from 'jquery';
import React from 'react';
import { createRoot } from 'react-dom/client';
import UserDocsPanel from '../components/UserDocsPanel/UserDocsPanel';
import UserDocsButton from '../components/UserDocsButton/UserDocsButton';
import { closeIfPathChanged, reloadAfterLogin } from '../state/userDocsStore';

// The button for each form, keyed by the form element.
// jQuery removes the data of an element when the element is replaced, so entwine properties
// can't be used to find the button again when the form is removed.
const buttons = new WeakMap();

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
      const header = this.getUserDocsHeader();
      if (!header || buttons.has(this[0])) {
        return;
      }
      // Render the button in its own element at the end of the header
      const holder = document.createElement('div');
      holder.className = 'userdocs-button-holder';
      header.appendChild(holder);
      const root = createRoot(holder);
      // The form keeps its ID when it's saved, so the replacement button gets the same key
      const slug = this.attr('data-userdocs-slug');
      root.render(<UserDocsButton slug={slug} buttonKey={`${this.attr('id')}:${slug}`} />);
      buttons.set(this[0], { root, holder });
    },

    onremove() {
      const button = buttons.get(this[0]);
      if (button) {
        button.root.unmount();
        button.holder.remove();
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
