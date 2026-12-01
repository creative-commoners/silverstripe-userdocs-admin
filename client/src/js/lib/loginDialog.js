import jQuery from 'jquery';

/**
 * Show the CMS login dialog, in the same way as the CMS does when a jQuery AJAX request finds that the session ended.
 */
export function showLoginDialog() {
  // The dialog is part of the CMS entwine code, so it isn't there outside the CMS
  if (typeof jQuery.fn.entwine !== 'function') {
    return;
  }
  const container = jQuery('.cms-container').entwine('ss');
  if (typeof container.showLoginDialog === 'function') {
    container.showLoginDialog();
  }
}
