/* global window, document */
import React, { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import PropTypes from 'prop-types';
import i18n from 'i18n';
import backend from 'lib/Backend';
import Button from 'components/Button/Button';
import {
  back,
  backToStart,
  close,
  collapse,
  expand,
  getOpenerElement,
  getState,
  navigate,
  subscribe,
} from '../../state/userDocsStore';
import { encodeSlug, getDocTarget, getSectionConfig, getSectionUrls } from '../../lib/docUrls';
import { showLoginDialog } from '../../lib/loginDialog';
import { getElementsOutside, setInert } from '../../lib/inertOutside';

export const PANEL_ID = 'userdocs-panel';

// Docs that were already loaded in this page load, keyed by slug
const docCache = new Map();

/**
 * Decode the ID from the fragment of a link. A fragment that isn't valid percent-encoding is used as it is.
 *
 * @param {string} fragment
 * @returns {string}
 */
function decodeId(fragment) {
  try {
    return decodeURIComponent(fragment);
  } catch (e) {
    return fragment;
  }
}

/**
 * Move focus to an element in the doc, as close as possible to what a browser does for a link to an ID.
 *
 * For a link to an ID, a browser scrolls to the element and starts the next tab from it,
 * but it only focuses the element if the element can get focus.
 * There's no API to start the next tab from an element, and changing the URL fragment would change the URL of the CMS.
 * So instead, an element that can't get focus is made focusable until it loses focus.
 * The next tab then goes to the first focusable element after it, and screen readers read it.
 *
 * @param {HTMLElement} element
 */
function focusElement(element) {
  if (element.tabIndex < 0 && !element.hasAttribute('tabindex')) {
    element.setAttribute('tabindex', '-1');
    const handleBlur = () => {
      // The element keeps focus when the browser window loses focus, and gets it back when the window does
      if (document.activeElement === element) {
        return;
      }
      element.removeAttribute('tabindex');
      element.removeEventListener('blur', handleBlur);
    };
    element.addEventListener('blur', handleBlur);
  }
  // The caller scrolls to the element
  element.focus({ preventScroll: true });
}

/**
 * Get whether the expanded panel covers the whole CMS, apart from its tab.
 * The styles for the panel set a CSS property for this, so that the breakpoint is only in the styles.
 *
 * @param {HTMLElement} element The element with the panel and its tab
 * @returns {boolean}
 */
function getCoversScreen(element) {
  return window.getComputedStyle(element).getPropertyValue('--userdocs-panel-covers-screen').trim() === '1';
}

/**
 * The reasons that a doc can fail to load
 */
export const LOAD_ERRORS = {
  NOT_FOUND: 'notFound',
  NEEDS_LOGIN: 'needsLogin',
  FORBIDDEN: 'forbidden',
  OTHER: 'other',
};

/**
 * An error for a doc that could not be loaded, with the reason from LOAD_ERRORS.
 */
export class DocLoadError extends Error {
  constructor(slug, reason) {
    super(`Could not load the doc "${slug}"`);
    this.reason = reason;
  }
}

/**
 * Get the reason that a response failed, from its status and headers.
 *
 * @param {Response} response
 * @returns {string} A value from LOAD_ERRORS
 */
function getLoadErrorReason(response) {
  if (response.status === 404) {
    return LOAD_ERRORS.NOT_FOUND;
  }
  if (response.status === 403) {
    // The CMS adds this header when the session has ended
    return response.headers.get('X-Reauthenticate') === '1' ? LOAD_ERRORS.NEEDS_LOGIN : LOAD_ERRORS.FORBIDDEN;
  }
  return LOAD_ERRORS.OTHER;
}

/**
 * Get a doc from the user docs section as JSON.
 * The promise is rejected with a DocLoadError if the doc can't be loaded.
 *
 * @param {string} slug
 * @returns {Promise<{slug: string, title: string, lang: string, link: string, html: string}>}
 */
export function fetchDoc(slug) {
  // Use the doc if it was already loaded
  if (docCache.has(slug)) {
    return Promise.resolve(docCache.get(slug));
  }
  // Load the doc from the user docs section, and keep it for next time
  const { panelUrl } = getSectionUrls();
  return backend.get(`${panelUrl}/${encodeSlug(slug)}`, {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  }).then((response) => response.json()).then((doc) => {
    docCache.set(slug, doc);
    return doc;
  }).catch((error) => {
    // Backend adds the response to the error for a response that failed.
    // Network errors and responses that aren't valid JSON have no response.
    const reason = error.response ? getLoadErrorReason(error.response) : LOAD_ERRORS.OTHER;
    throw new DocLoadError(slug, reason);
  });
}

/**
 * Get the message to show for a doc that could not be loaded.
 *
 * @param {string} reason A value from LOAD_ERRORS
 * @returns {string}
 */
function getLoadErrorMessage(reason) {
  switch (reason) {
    case LOAD_ERRORS.NOT_FOUND:
      return i18n._t('UserDocsAdmin.PanelNotFound', 'This page of the user docs doesn\'t exist.');
    case LOAD_ERRORS.NEEDS_LOGIN:
      return i18n._t('UserDocsAdmin.PanelNeedsLogin', 'You need to log in again to see the user docs.');
    case LOAD_ERRORS.FORBIDDEN:
      return i18n._t('UserDocsAdmin.PanelForbidden', 'You don\'t have access to the user docs.');
    default:
      return i18n._t('UserDocsAdmin.PanelLoadError', 'The user docs could not be loaded. Try again later.');
  }
}

/**
 * A panel at the side of the CMS that shows user docs.
 * Its state is in userDocsStore, so buttons anywhere in the CMS can open it.
 */
const UserDocsPanel = ({ fetchDocFn = fetchDoc, showLoginDialogFn = showLoginDialog }) => {
  const {
    isOpen,
    isCollapsed,
    slug,
    hash,
    scrollTop,
    history,
    loginCount,
  } = useSyncExternalStore(subscribe, getState);
  const [doc, setDoc] = useState(null);
  // The reason that the doc could not be loaded, from LOAD_ERRORS
  const [loadError, setLoadError] = useState(null);
  // Holds the panel and its tab
  const holderRef = useRef(null);
  const panelRef = useRef(null);
  const toggleRef = useRef(null);
  const bodyRef = useRef(null);
  const contentRef = useRef(null);
  // Goes up for each request, so that only the latest request changes the state
  const requestID = useRef(0);
  // True if focus goes into the doc after it loads
  const focusDocOnLoad = useRef(false);
  // Tells screen reader users which doc loaded, when focus doesn't go into the doc
  const [announcement, setAnnouncement] = useState('');
  // True if the panel covers the whole CMS when it's expanded, for example on narrow screens
  const [coversScreen, setCoversScreen] = useState(false);

  /**
   * Get the element with the given ID if it's in the doc.
   *
   * @returns {HTMLElement|null}
   */
  const getElementInDoc = (id) => {
    const element = id ? document.getElementById(id) : null;
    return element && contentRef.current?.contains(element) ? element : null;
  };

  /**
   * Scroll to the element with the given ID if it's in the doc, and move focus to it.
   */
  const goToId = (id) => {
    const element = getElementInDoc(id);
    if (element) {
      element.scrollIntoView();
      focusElement(element);
    }
  };

  /**
   * Load the current doc. If the session has ended, show the CMS login dialog.
   */
  const loadDoc = () => {
    requestID.current += 1;
    const thisRequestID = requestID.current;
    setDoc(null);
    setLoadError(null);
    setAnnouncement('');
    fetchDocFn(slug)
      .then((loadedDoc) => {
        if (thisRequestID === requestID.current) {
          setDoc(loadedDoc);
        }
      })
      .catch((error) => {
        if (thisRequestID !== requestID.current) {
          return;
        }
        const reason = error instanceof DocLoadError ? error.reason : LOAD_ERRORS.OTHER;
        setLoadError(reason);
        if (reason === LOAD_ERRORS.NEEDS_LOGIN) {
          showLoginDialogFn();
        }
      });
  };

  // Load the doc each time the slug changes
  useEffect(() => {
    if (isOpen && slug) {
      // Focus is lost if it's in the doc that is replaced, or it's still outside the panel after the panel opens.
      // So move it to the panel while the doc loads, and into the doc after it loads.
      // Focus on a button in the panel header stays there, so the button can be used again.
      const panel = panelRef.current;
      const { activeElement } = document;
      focusDocOnLoad.current = !panel?.contains(activeElement)
        || activeElement === panel
        || Boolean(contentRef.current?.contains(activeElement));
      if (focusDocOnLoad.current) {
        panel?.focus();
      }
      loadDoc();
    } else {
      // Ignore the result of a request that is still running
      requestID.current += 1;
    }
  }, [isOpen, slug]);

  // Load the doc again after the user logs in, if it failed because the session had ended
  useEffect(() => {
    if (loginCount > 0 && loadError === LOAD_ERRORS.NEEDS_LOGIN) {
      loadDoc();
    }
  }, [loginCount]);

  // Show the element a new doc was opened at, the place it was at before going back, or the top of the doc
  useEffect(() => {
    if (!doc) {
      return;
    }
    const target = getElementInDoc(hash);
    if (target) {
      target.scrollIntoView();
    } else if (bodyRef.current) {
      bodyRef.current.scrollTop = scrollTop ?? 0;
    }
    // Only move focus into the doc if it's still on the panel, where it was put while the doc loaded.
    // Otherwise the user moved focus while the doc loaded, so leave it there.
    const shouldFocusDoc = focusDocOnLoad.current && document.activeElement === panelRef.current;
    focusDocOnLoad.current = false;
    if (!shouldFocusDoc) {
      setAnnouncement(i18n.inject(i18n._t('UserDocsAdmin.PanelDocLoaded', 'Showing {title}'), { title: doc.title }));
      return;
    }
    // Screen readers read the title of the new doc, or the element it was opened at.
    // If the doc has no title, focus stays on the panel.
    const focusTarget = target ?? contentRef.current?.querySelector('h1');
    if (focusTarget) {
      focusElement(focusTarget);
    }
    // The hash and scroll position only change with the slug, which loads a new doc
  }, [doc]);

  // Move focus back to the button that opened the panel when the panel closes
  const wasOpen = useRef(false);
  useEffect(() => {
    if (!isOpen && wasOpen.current) {
      getOpenerElement()?.focus();
    }
    wasOpen.current = isOpen;
  }, [isOpen]);

  // The collapsed panel is moved off the screen, but it keeps its doc and scroll position.
  // Make it inert so that keyboard and screen reader users can't get to it.
  // Focus moves to the toggle button on the tab when the panel collapses.
  // When the panel expands, focus stays on the toggle button if it was used, and otherwise moves into the panel.
  const wasCollapsed = useRef(false);
  useEffect(() => {
    if (!isOpen) {
      wasCollapsed.current = false;
      return;
    }
    panelRef.current?.toggleAttribute('inert', isCollapsed);
    if (isCollapsed) {
      toggleRef.current?.focus();
    } else if (wasCollapsed.current && document.activeElement !== toggleRef.current) {
      panelRef.current?.focus();
    }
    wasCollapsed.current = isCollapsed;
  }, [isOpen, isCollapsed]);

  // Check if the panel covers the whole CMS each time the window changes size
  useEffect(() => {
    if (!isOpen) {
      return undefined;
    }
    const updateCoversScreen = () => {
      setCoversScreen(holderRef.current ? getCoversScreen(holderRef.current) : false);
    };
    updateCoversScreen();
    window.addEventListener('resize', updateCoversScreen);
    return () => {
      window.removeEventListener('resize', updateCoversScreen);
      // The window can change size while the panel is closed, so check again when it opens
      setCoversScreen(false);
    };
  }, [isOpen]);

  // While the expanded panel covers the whole CMS, the CMS can't be used, so make the rest of the page inert.
  // CMS dialogs that open after this, such as the login dialog, can still be used.
  useEffect(() => {
    const holder = holderRef.current;
    if (!isOpen || isCollapsed || !coversScreen || !holder) {
      return undefined;
    }
    const elements = getElementsOutside(holder);
    // Focus is lost if it's in an element that becomes inert, so move it to the panel
    if (elements.some((element) => element.contains(document.activeElement))) {
      panelRef.current?.focus();
    }
    setInert(elements, true);
    return () => setInert(elements, false);
  }, [isOpen, isCollapsed, coversScreen]);

  // Close the panel when escape is released inside it or its tab.
  // Modals close on keyup. If the panel closed on keydown, focus would go back to a button in a modal
  // before the keyup, and the keyup would then close the modal too.
  useEffect(() => {
    if (!isOpen) {
      return undefined;
    }
    const handleKeyUp = (event) => {
      if (event.key === 'Escape' && holderRef.current?.contains(document.activeElement)) {
        close();
      }
    };
    document.addEventListener('keyup', handleKeyUp);
    return () => document.removeEventListener('keyup', handleKeyUp);
  }, [isOpen]);

  /**
   * Handle a click on a link in the doc, so that the link doesn't leave the CMS page.
   */
  const handleContentClick = (event) => {
    const link = event.target.closest('a[href]');
    if (!link || !event.currentTarget.contains(link)) {
      return;
    }
    // The browser handles clicks that open the link somewhere else, for example ctrl + click for a new tab
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
      return;
    }
    // Links to an ID in the doc scroll to it
    const href = link.getAttribute('href');
    if (href.startsWith('#')) {
      event.preventDefault();
      goToId(decodeId(href.slice(1)));
      return;
    }
    // The browser handles links that aren't valid URLs, and links that aren't web pages such as mailto: links
    let url;
    try {
      url = new URL(href, document.baseURI);
    } catch (e) {
      return;
    }
    if (url.protocol !== 'http:' && url.protocol !== 'https:') {
      return;
    }
    event.preventDefault();
    const target = getDocTarget(url, getSectionUrls().docsUrl);
    if (!target) {
      // Other links open in a new tab, so that the CMS page isn't left with unsaved changes
      window.open(url.href, '_blank', 'noopener,noreferrer');
      return;
    }
    // Links to the current doc scroll to the heading, and links to other docs open in the panel
    if (target.slug === slug) {
      goToId(target.hash);
      return;
    }
    navigate(target.slug, target.hash, bodyRef.current?.scrollTop ?? 0);
  };

  if (!isOpen) {
    return null;
  }

  // Going back to the first doc disables or removes the button that was used,
  // so keep focus in the panel. Otherwise escape no longer closes it. Focus then goes into the doc after it loads.
  const goBack = (goBackFn, isLastStep) => {
    goBackFn();
    if (isLastStep) {
      panelRef.current?.focus();
    }
  };

  const backLabel = i18n._t('UserDocsAdmin.PanelBack', 'Back');
  const backToStartLabel = i18n._t('UserDocsAdmin.PanelBackToStart', 'Back to start');
  // Name the user docs in the same way as the user docs section in the CMS menu
  const { menuTitle } = getSectionConfig();
  const closeLabel = i18n.inject(i18n._t('UserDocsAdmin.PanelClose', 'Close {title}'), { title: menuTitle });
  const openLabel = i18n.inject(i18n._t('UserDocsAdmin.PanelOpenUserDocs', 'Open {title}'), { title: menuTitle });

  // The visible text of the toggle button is short, so that the tab is small.
  // Its label for screen readers includes the visible text, so voice control users can say what they see.
  const toggleText = isCollapsed ? menuTitle : i18n._t('UserDocsAdmin.PanelCollapseShort', 'Collapse');
  const toggleLabel = isCollapsed
    ? i18n.inject(i18n._t('UserDocsAdmin.PanelExpand', 'Expand {title}'), { title: menuTitle })
    : i18n.inject(i18n._t('UserDocsAdmin.PanelCollapse', 'Collapse {title}'), { title: menuTitle });

  const renderBody = () => {
    if (loadError) {
      return (
        <p className="alert alert-danger userdocs-panel__message" role="alert">
          {getLoadErrorMessage(loadError)}
        </p>
      );
    }
    if (!doc) {
      return (
        <p className="userdocs-panel__message" role="status">
          {i18n._t('UserDocsAdmin.PanelLoading', 'Loading...')}
        </p>
      );
    }
    return (
      // The click handler catches clicks on the links in the doc, which can be used with the keyboard.
      // The div itself isn't interactive, so it doesn't need a role or a key handler.
      // The container gives the doc the same width and spacing as in the user docs section.
      <div
        ref={contentRef}
        className="userdocs-content"
        lang={doc.lang}
        onClick={handleContentClick}
      >
        <div
          className="user-docs-container"
          // The HTML is rendered from markdown files in the code base, in the same way as the user docs section
          // eslint-disable-next-line react/no-danger
          dangerouslySetInnerHTML={{ __html: doc.html }}
        />
      </div>
    );
  };

  return (
    <div
      ref={holderRef}
      className={`userdocs-panel${isCollapsed ? ' userdocs-panel--collapsed' : ''}`}
    >
      <div className="userdocs-panel__tab">
        <Button
          innerRef={toggleRef}
          icon={isCollapsed ? 'angle-double-left' : 'angle-double-right'}
          className="userdocs-panel__toggle"
          onClick={isCollapsed ? expand : collapse}
          aria-controls={PANEL_ID}
          aria-label={toggleLabel}
        >
          <span className="userdocs-panel__tab-label">{toggleText}</span>
        </Button>
        {isCollapsed && (
          <Button
            icon="cancel"
            noText
            className="userdocs-panel__tab-close"
            onClick={close}
            title={closeLabel}
          >
            {closeLabel}
          </Button>
        )}
      </div>
      <aside
        id={PANEL_ID}
        ref={panelRef}
        className="userdocs-panel__panel"
        aria-labelledby={`${PANEL_ID}-title`}
        tabIndex="-1"
      >
        <div className="userdocs-panel__header">
          <h2 id={`${PANEL_ID}-title`} className="visually-hidden">
            {doc ? doc.title : menuTitle}
          </h2>
          <Button
            icon="left-open-big"
            className="userdocs-panel__back"
            onClick={() => goBack(back, history.length === 1)}
            disabled={history.length === 0}
          >
            <span className="btn__title">{backLabel}</span>
          </Button>
          {history.length > 1 && (
            <Button
              icon="angle-double-left"
              className="userdocs-panel__back-to-start userdocs-panel__compact"
              onClick={() => goBack(backToStart, true)}
            >
              <span className="btn__title userdocs-panel__compact-label">{backToStartLabel}</span>
            </Button>
          )}
          <div className="userdocs-panel__actions">
            {doc && (
              <Button
                tag="a"
                outline
                icon="external-link"
                className="userdocs-panel__open-link userdocs-panel__compact"
                href={doc.link}
                target="_blank"
                rel="noopener noreferrer"
              >
                <span className="btn__title userdocs-panel__compact-label">
                  {openLabel}
                </span>
              </Button>
            )}
            <Button
              icon="cancel"
              noText
              className="btn--icon-xl userdocs-panel__close"
              onClick={close}
              title={closeLabel}
            >
              {closeLabel}
            </Button>
          </div>
        </div>
        <div ref={bodyRef} className="userdocs-panel__body panel--padded">
          {renderBody()}
        </div>
        <p className="visually-hidden" role="status">{announcement}</p>
      </aside>
    </div>
  );
};

UserDocsPanel.propTypes = {
  fetchDocFn: PropTypes.func,
  showLoginDialogFn: PropTypes.func,
};

export default UserDocsPanel;
