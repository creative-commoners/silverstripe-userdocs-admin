/**
 * State of the in-context docs panel, shared by the panel and all of the buttons that open it.
 * Not using component state because otherwise-unrelated components (buttons and the panel) need to interact.
 * All of them are in this module's bundle, so the state is kept here instead of in the global Redux store.
 * Components read it with React's useSyncExternalStore().
 */

const initialState = {
  isOpen: false,
  // True if the panel is collapsed to a tab at the edge of the CMS
  isCollapsed: false,
  // The doc that is shown in the panel
  slug: null,
  // The ID of the element to scroll to after the doc loads
  hash: null,
  // The scroll position to go back to after the doc loads
  scrollTop: null,
  // The docs to go back to, with the doc that was opened first at the start.
  // Each item has the slug of the doc and the scroll position to go back to.
  history: [],
  // The key of the button that opened the panel
  openerKey: null,
  // The URL path of the CMS page when the panel was opened
  openerPath: null,
  // Goes up each time the user logs in again while the panel is open
  loginCount: 0,
};

let state = initialState;

// The buttons that are in the page, keyed by their button key. Each value has the element, the slug and isFormButton.
// A button that is rendered again in the same place, for example after a form is saved, uses the same key.
// So focus can go back to the button that opened the panel, even if it was replaced.
const buttonElements = new Map();

// The key of the button that opened the panel.
// Unlike the state, it's kept after the panel closes, so that focus can go back to the button.
let lastOpenerKey = null;

const listeners = new Set();

function notifyListeners() {
  listeners.forEach((listener) => listener());
}

function setState(changes) {
  state = { ...state, ...changes };
  notifyListeners();
}

export function getState() {
  return state;
}

/**
 * Call the listener each time the state changes.
 *
 * @returns {function} A function that stops calling the listener
 */
export function subscribe(listener) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

/**
 * Add a button to the buttons that can open the panel.
 *
 * @param {string} buttonKey A key that is the same each time the button is rendered in the same place
 * @param {HTMLElement} element
 * @param {string} slug The doc that the button opens
 * @param {boolean} isFormButton True if the button is in a form, false if it is in a toolbar or header
 * @returns {function} A function that removes the button
 */
export function registerButton(buttonKey, element, slug, isFormButton = false) {
  const button = { element, slug, isFormButton };
  buttonElements.set(buttonKey, button);
  notifyListeners();
  return () => {
    // A button that replaced this one can have registered already
    if (buttonElements.get(buttonKey) === button) {
      buttonElements.delete(buttonKey);
      notifyListeners();
    }
  };
}

/**
 * Check if the page has a toolbar or header button for the doc. Form buttons do not count.
 *
 * @param {string|undefined} slug
 * @returns {boolean}
 */
export function hasHeaderButtonForSlug(slug) {
  if (!slug) {
    return false;
  }
  for (const button of buttonElements.values()) {
    if (!button.isFormButton && button.slug === slug) {
      return true;
    }
  }
  return false;
}

/**
 * Open the panel at the given doc.
 *
 * @param {string} slug
 * @param {string|null} buttonKey The key of the button that opens the panel
 */
export function open(slug, buttonKey = null) {
  lastOpenerKey = buttonKey;
  setState({
    isOpen: true,
    isCollapsed: false,
    slug,
    hash: null,
    scrollTop: null,
    history: [],
    openerKey: buttonKey,
    openerPath: window.location.pathname,
  });
}

export function close() {
  if (state.isOpen) {
    setState(initialState);
  }
}

/**
 * Collapse the panel to a tab at the edge of the CMS. The panel keeps its doc, scroll position and history.
 */
export function collapse() {
  if (state.isOpen && !state.isCollapsed) {
    setState({ isCollapsed: true });
  }
}

/**
 * Expand the panel again after it was collapsed.
 */
export function expand() {
  if (state.isOpen && state.isCollapsed) {
    setState({ isCollapsed: false });
  }
}

/**
 * Show another doc in the panel. The current doc can be shown again with back().
 *
 * @param {string} slug
 * @param {string|null} hash The ID of the element to scroll to
 * @param {number} scrollTop The scroll position of the current doc, to go back to with back()
 */
export function navigate(slug, hash = null, scrollTop = 0) {
  if (!state.isOpen) {
    return;
  }
  setState({
    slug,
    hash,
    scrollTop: null,
    history: [...state.history, { slug: state.slug, scrollTop }],
  });
}

/**
 * Show a doc from the history at the scroll position it had, and remove it and the docs after it from the history.
 *
 * @param {number} index
 */
function goToHistory(index) {
  const { slug, scrollTop } = state.history[index];
  setState({
    slug,
    hash: null,
    scrollTop,
    history: state.history.slice(0, index),
  });
}

/**
 * Show the doc that was shown before the current one.
 */
export function back() {
  if (state.history.length === 0) {
    return;
  }
  goToHistory(state.history.length - 1);
}

/**
 * Show the doc that the panel was opened at.
 */
export function backToStart() {
  if (state.history.length === 0) {
    return;
  }
  goToHistory(0);
}

/**
 * Tell the panel that the user logged in again, so it can load a doc that failed because the session had ended.
 */
export function reloadAfterLogin() {
  if (state.isOpen) {
    setState({ loginCount: state.loginCount + 1 });
  }
}

/**
 * Get the button that opened the panel, if it's still in the page.
 *
 * @returns {HTMLElement|null}
 */
export function getOpenerElement() {
  const element = lastOpenerKey === null ? null : buttonElements.get(lastOpenerKey)?.element;
  return element?.isConnected ? element : null;
}

/**
 * Close the panel if the CMS has gone to another URL since the panel was opened.
 */
export function closeIfPathChanged() {
  if (state.isOpen && window.location.pathname !== state.openerPath) {
    close();
  }
}

/**
 * Close the panel if another button opened it and the URL path has changed since.
 * The panel stays open if the given button opened it.
 *
 * @param {string|null} buttonKey The key of the button on the current screen, or null if there is no button
 */
export function closeIfScreenChanged(buttonKey) {
  if (state.openerKey !== buttonKey) {
    closeIfPathChanged();
  }
}
