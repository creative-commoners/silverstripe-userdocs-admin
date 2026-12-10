/* global jest, test, expect, describe, beforeEach, afterEach, document, window */
import React from 'react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import backend from 'lib/Backend';
import UserDocsPanel, { DocLoadError, fetchDoc, LOAD_ERRORS } from '../UserDocsPanel';
import {
  close,
  collapse,
  expand,
  getState,
  navigate,
  open,
  registerButton,
  reloadAfterLogin,
} from '../../../state/userDocsStore';

jest.mock('lib/Backend', () => ({
  get: jest.fn(),
}));

jest.mock('lib/Config', () => ({
  getSection: () => ({
    docsUrl: 'http://localhost/admin/user-docs/docs',
    panelUrl: 'http://localhost/admin/user-docs/panel',
    menuTitle: 'Help centre',
  }),
}));

const DOCS = {
  'pages/page': {
    slug: 'pages/page',
    title: 'Page',
    lang: 'en',
    link: 'http://localhost/admin/user-docs/docs/pages/page',
    html: '<h1 id="userdocs-page">Page</h1>'
      + '<p><a href="admin/user-docs/docs/pages/page_basics">Page basics</a></p>'
      + '<p><a href="admin/user-docs/docs/pages/page#userdocs-more">More</a></p>'
      + '<p><a href="admin/user-docs/docs/pages/page_basics#userdocs-steps">Steps</a></p>'
      + '<p><a href="#userdocs-more">Jump</a></p>'
      + '<p><a href="https://example.com/">Example</a></p>'
      + '<p><a href="#50%off">Odd</a></p>'
      + '<p><a href="http://[">Broken</a></p>'
      + '<p><a href="mailto:help@example.com">Email</a></p>'
      + '<h2 id="userdocs-more">More</h2>',
  },
  'pages/page_basics': {
    slug: 'pages/page_basics',
    title: 'Page basics',
    lang: 'fr',
    link: 'http://localhost/admin/user-docs/docs/pages/page_basics',
    html: '<h1 id="userdocs-page-basics">Page basics</h1><h2 id="userdocs-steps">Steps</h2>',
  },
  'pages/no_title': {
    slug: 'pages/no_title',
    title: 'No title',
    lang: 'en',
    link: 'http://localhost/admin/user-docs/docs/pages/no_title',
    html: '<p>No title</p>',
  },
};

const fetchDocFn = jest.fn((slug) => (
  DOCS[slug] ? Promise.resolve(DOCS[slug]) : Promise.reject(new Error('Missing'))
));

let windowOpen;
beforeEach(() => {
  fetchDocFn.mockClear();
  windowOpen = jest.spyOn(window, 'open').mockImplementation(() => null);
  window.HTMLElement.prototype.scrollIntoView = jest.fn();
});
afterEach(() => {
  act(() => close());
  windowOpen.mockRestore();
});

async function openPanel(slug, buttonKey = null) {
  render(<UserDocsPanel fetchDocFn={fetchDocFn} />);
  act(() => open(slug, buttonKey));
  await screen.findByText('More', { selector: 'h2' });
}

/**
 * Press and release escape as a browser does. The key is released on the element that has focus at that time.
 */
function pressEscape(element) {
  fireEvent.keyDown(element, { key: 'Escape' });
  fireEvent.keyUp(document.activeElement, { key: 'Escape' });
}

/**
 * Click the element, and get whether the panel stopped the browser from following the link.
 * The browser's default action is always stopped afterwards, because jsdom can't follow links.
 */
function clickAndCheckPrevented(element, options = {}) {
  let wasPrevented = null;
  const recordDefault = (event) => {
    wasPrevented = event.defaultPrevented;
    event.preventDefault();
  };
  window.addEventListener('click', recordDefault);
  fireEvent.click(element, options);
  window.removeEventListener('click', recordDefault);
  return wasPrevented;
}

function getAnnouncement() {
  return document.querySelector('.userdocs-panel__panel > [role="status"]').textContent;
}

test('UserDocsPanel renders nothing while closed', () => {
  const { container } = render(<UserDocsPanel fetchDocFn={fetchDocFn} />);

  expect(container.innerHTML).toBe('');
});

test('UserDocsPanel shows the doc it is opened at, and moves focus to its title', async () => {
  await openPanel('pages/page');

  expect(fetchDocFn).toHaveBeenCalledWith('pages/page');
  expect(document.activeElement).toBe(screen.getByText('Page', { selector: 'h1' }));
  expect(getAnnouncement()).toBe('');
  expect(screen.getByRole('complementary', { name: 'Page' })).not.toBeNull();
  const openLink = screen.getByText('Open Help centre').closest('a');
  expect(openLink.getAttribute('href')).toBe(DOCS['pages/page'].link);
  expect(openLink.getAttribute('target')).toBe('_blank');
  expect(screen.getByRole('button', { name: 'Back' }).disabled).toBe(true);
});

test('UserDocsPanel shows a message while the doc loads, with focus on the panel', () => {
  render(<UserDocsPanel fetchDocFn={() => new Promise(() => null)} />);

  act(() => open('pages/page'));

  expect(screen.getByText('Loading...').getAttribute('role')).toBe('status');
  expect(document.activeElement).toBe(screen.getByRole('complementary', { name: 'Help centre' }));
});

test('UserDocsPanel leaves focus where the user moved it while the doc loaded', async () => {
  const outside = document.createElement('input');
  document.body.appendChild(outside);
  let resolveDoc;
  render(<UserDocsPanel fetchDocFn={() => new Promise((resolve) => { resolveDoc = resolve; })} />);
  act(() => open('pages/page'));
  outside.focus();

  await act(async () => resolveDoc(DOCS['pages/page']));

  expect(document.activeElement).toBe(outside);
  expect(getAnnouncement()).toBe('Showing Page');
  outside.remove();
});

test('UserDocsPanel keeps focus on the panel if the doc has no title', async () => {
  render(<UserDocsPanel fetchDocFn={fetchDocFn} />);

  act(() => open('pages/no_title'));
  await screen.findByText('No title', { selector: 'p' });

  expect(document.activeElement).toBe(screen.getByRole('complementary'));
});

test.each([
  ['missing doc', LOAD_ERRORS.NOT_FOUND, 'This page of the user docs doesn\'t exist.'],
  ['session that has ended', LOAD_ERRORS.NEEDS_LOGIN, 'You need to log in again to see the user docs.'],
  ['no access', LOAD_ERRORS.FORBIDDEN, 'You don\'t have access to the user docs.'],
  ['other error', LOAD_ERRORS.OTHER, 'The user docs could not be loaded. Try again later.'],
])('UserDocsPanel shows an alert for a %s', async (name, reason, expectedMessage) => {
  render(<UserDocsPanel fetchDocFn={(slug) => Promise.reject(new DocLoadError(slug, reason))} />);

  act(() => open('pages/page'));

  expect((await screen.findByRole('alert')).textContent).toBe(expectedMessage);
});

test('UserDocsPanel shows the CMS login dialog when the session has ended', async () => {
  const showLoginDialogFn = jest.fn();
  render(
    <UserDocsPanel
      fetchDocFn={(slug) => Promise.reject(new DocLoadError(slug, LOAD_ERRORS.NEEDS_LOGIN))}
      showLoginDialogFn={showLoginDialogFn}
    />
  );

  act(() => open('pages/page'));
  await screen.findByRole('alert');

  expect(showLoginDialogFn).toHaveBeenCalledTimes(1);
});

test('UserDocsPanel only shows the CMS login dialog when the session has ended', async () => {
  const showLoginDialogFn = jest.fn();
  render(
    <UserDocsPanel
      fetchDocFn={(slug) => Promise.reject(new DocLoadError(slug, LOAD_ERRORS.FORBIDDEN))}
      showLoginDialogFn={showLoginDialogFn}
    />
  );

  act(() => open('pages/page'));
  await screen.findByRole('alert');

  expect(showLoginDialogFn).not.toHaveBeenCalled();
});

test('UserDocsPanel loads the doc again after the user logs in', async () => {
  const fetchAfterLogin = jest.fn()
    .mockImplementationOnce((slug) => Promise.reject(new DocLoadError(slug, LOAD_ERRORS.NEEDS_LOGIN)))
    .mockImplementation((slug) => Promise.resolve(DOCS[slug]));
  render(<UserDocsPanel fetchDocFn={fetchAfterLogin} showLoginDialogFn={() => null} />);
  act(() => open('pages/page'));
  await screen.findByRole('alert');

  act(() => reloadAfterLogin());

  await screen.findByText('More', { selector: 'h2' });
  expect(fetchAfterLogin).toHaveBeenCalledTimes(2);
  expect(screen.queryByRole('alert')).toBeNull();
});

test('UserDocsPanel does not load a doc again after login if it already loaded', async () => {
  await openPanel('pages/page');

  act(() => reloadAfterLogin());

  expect(fetchDocFn).toHaveBeenCalledTimes(1);
  expect(screen.getByText('More', { selector: 'h2' })).not.toBeNull();
});

test('UserDocsPanel shows the general alert for an error without a reason', async () => {
  render(<UserDocsPanel fetchDocFn={fetchDocFn} />);

  act(() => open('missing/doc'));

  expect((await screen.findByRole('alert')).textContent).toBe('The user docs could not be loaded. Try again later.');
});

test('UserDocsPanel opens links to other docs in the panel, and moves focus to the title', async () => {
  await openPanel('pages/page');
  const link = screen.getByText('Page basics');
  link.focus();

  fireEvent.click(link);
  await screen.findByText('Page basics', { selector: 'h1' });

  expect(getState().slug).toBe('pages/page_basics');
  expect(document.activeElement).toBe(screen.getByText('Page basics', { selector: 'h1' }));
  expect(screen.getByRole('button', { name: 'Back' }).disabled).toBe(false);
  // The doc has the language it was written in
  expect(document.querySelector('.userdocs-content').getAttribute('lang')).toBe('fr');
  expect(windowOpen).not.toHaveBeenCalled();
});

test('UserDocsPanel moves focus to the element that a link to another doc goes to', async () => {
  await openPanel('pages/page');
  const link = screen.getByText('Steps', { selector: 'a' });
  link.focus();

  fireEvent.click(link);
  const heading = await screen.findByText('Steps', { selector: 'h2' });

  expect(document.activeElement).toBe(heading);
  expect(window.HTMLElement.prototype.scrollIntoView.mock.contexts[0]).toBe(heading);
});

test('UserDocsPanel goes back to the previous doc, and keeps focus on the back button', async () => {
  await openPanel('pages/page');
  act(() => navigate('pages/page_basics'));
  await screen.findByText('Page basics', { selector: 'h1' });
  act(() => navigate('pages/page'));
  await screen.findByText('More', { selector: 'h2' });
  const backButton = screen.getByRole('button', { name: 'Back' });
  backButton.focus();

  fireEvent.click(backButton);

  await screen.findByText('Page basics', { selector: 'h1' });
  expect(getState().slug).toBe('pages/page_basics');
  expect(document.activeElement).toBe(backButton);
  expect(getAnnouncement()).toBe('Showing Page basics');
});

test('UserDocsPanel moves focus to the title when going back disables the back button', async () => {
  await openPanel('pages/page');
  fireEvent.click(screen.getByText('Page basics'));
  await screen.findByText('Page basics', { selector: 'h1' });
  screen.getByRole('button', { name: 'Back' }).focus();

  fireEvent.click(screen.getByRole('button', { name: 'Back' }));

  await screen.findByText('More', { selector: 'h2' });
  expect(getState().slug).toBe('pages/page');
  expect(screen.getByRole('button', { name: 'Back' }).disabled).toBe(true);
  expect(document.activeElement).toBe(screen.getByText('Page', { selector: 'h1' }));
});

test('UserDocsPanel only shows "Back to start" after going to more than one other doc', async () => {
  await openPanel('pages/page');
  expect(screen.queryByText('Back to start')).toBeNull();

  act(() => navigate('pages/page_basics'));
  expect(screen.queryByText('Back to start')).toBeNull();
  act(() => navigate('pages/page'));
  fireEvent.click(await screen.findByText('Back to start'));

  expect(getState().slug).toBe('pages/page');
  expect(getState().history).toEqual([]);
});

test.each([
  ['an anchor link', 'Jump'],
  ['a link to a heading in the same doc', 'More'],
])('UserDocsPanel scrolls to the heading for %s', async (name, linkText) => {
  await openPanel('pages/page');

  fireEvent.click(screen.getByText(linkText, { selector: 'a' }));

  expect(window.HTMLElement.prototype.scrollIntoView).toHaveBeenCalledTimes(1);
  expect(window.HTMLElement.prototype.scrollIntoView.mock.contexts[0].id).toBe('userdocs-more');
  expect(getState().slug).toBe('pages/page');
  expect(document.activeElement.id).toBe('userdocs-more');
});

test('UserDocsPanel makes the element a link goes to focusable until it loses focus', async () => {
  await openPanel('pages/page');
  const heading = screen.getByText('More', { selector: 'h2' });

  fireEvent.click(screen.getByText('Jump'));
  expect(heading.getAttribute('tabindex')).toBe('-1');

  screen.getByLabelText('Close Help centre').focus();
  expect(heading.hasAttribute('tabindex')).toBe(false);
});

test('UserDocsPanel keeps the element a link goes to focusable while the window loses focus', async () => {
  await openPanel('pages/page');
  const heading = screen.getByText('More', { selector: 'h2' });
  fireEvent.click(screen.getByText('Jump'));

  // The element still has focus when the window loses focus
  fireEvent.blur(heading);

  expect(document.activeElement).toBe(heading);
  expect(heading.getAttribute('tabindex')).toBe('-1');
});

test('UserDocsPanel ignores an anchor link that is not valid percent-encoding', async () => {
  await openPanel('pages/page');

  fireEvent.click(screen.getByText('Odd'));

  expect(window.HTMLElement.prototype.scrollIntoView).not.toHaveBeenCalled();
  expect(getState().slug).toBe('pages/page');
});

test.each([
  ['ctrl', { ctrlKey: true }],
  ['cmd', { metaKey: true }],
  ['shift', { shiftKey: true }],
  ['alt', { altKey: true }],
])('UserDocsPanel lets the browser handle a %s + click on a link', async (name, options) => {
  await openPanel('pages/page');

  const wasPrevented = clickAndCheckPrevented(screen.getByText('Page basics'), options);

  expect(wasPrevented).toBe(false);
  expect(getState().slug).toBe('pages/page');
});

test.each([
  ['a link that is not a valid URL', 'Broken'],
  ['a link that is not to a web page', 'Email'],
])('UserDocsPanel lets the browser handle %s', async (name, linkText) => {
  await openPanel('pages/page');

  const wasPrevented = clickAndCheckPrevented(screen.getByText(linkText));

  expect(wasPrevented).toBe(false);
  expect(windowOpen).not.toHaveBeenCalled();
  expect(getState().slug).toBe('pages/page');
});

test('UserDocsPanel goes back to the place the previous doc was scrolled to', async () => {
  await openPanel('pages/page');
  const body = document.querySelector('.userdocs-panel__body');
  // jsdom has no layout, so the scroll position is set by hand
  Object.defineProperty(body, 'scrollTop', { value: 120, writable: true });
  fireEvent.click(screen.getByText('Page basics'));
  await screen.findByText('Page basics', { selector: 'h1' });
  expect(body.scrollTop).toBe(0);

  fireEvent.click(screen.getByRole('button', { name: 'Back' }));

  await screen.findByText('More', { selector: 'h2' });
  expect(body.scrollTop).toBe(120);
});

test('UserDocsPanel opens other links in a new tab', async () => {
  await openPanel('pages/page');

  fireEvent.click(screen.getByText('Example'));

  expect(windowOpen).toHaveBeenCalledWith('https://example.com/', '_blank', 'noopener,noreferrer');
  expect(getState().slug).toBe('pages/page');
});

test('UserDocsPanel closes when escape is pressed inside it, and focus goes back to the button', async () => {
  const button = document.createElement('button');
  document.body.appendChild(button);
  const unregister = registerButton('form:pages/page', button);
  await openPanel('pages/page', 'form:pages/page');

  pressEscape(document.activeElement);

  expect(getState().isOpen).toBe(false);
  expect(screen.queryByRole('complementary')).toBeNull();
  expect(document.activeElement).toBe(button);
  unregister();
  button.remove();
});

test('UserDocsPanel does not pass escape on to the element that gets focus when it closes', async () => {
  // A modal that closes when escape is released in it, with the button that opened the panel
  const modal = document.createElement('div');
  const button = document.createElement('button');
  modal.appendChild(button);
  document.body.appendChild(modal);
  const modalKeyUp = jest.fn();
  modal.addEventListener('keyup', modalKeyUp);
  const unregister = registerButton('form:pages/page', button);
  await openPanel('pages/page', 'form:pages/page');

  pressEscape(document.activeElement);

  expect(getState().isOpen).toBe(false);
  expect(document.activeElement).toBe(button);
  expect(modalKeyUp).not.toHaveBeenCalled();
  unregister();
  modal.remove();
});

test('UserDocsPanel ignores escape outside it', async () => {
  const outside = document.createElement('input');
  document.body.appendChild(outside);
  await openPanel('pages/page');
  outside.focus();

  pressEscape(outside);

  expect(getState().isOpen).toBe(true);
  outside.remove();
});

test('UserDocsPanel closes with its close button', async () => {
  await openPanel('pages/page');

  fireEvent.click(screen.getByLabelText('Close Help centre'));

  expect(getState().isOpen).toBe(false);
});

test('UserDocsPanel collapses to its tab, which shows the menu title, and moves focus to the expand button', async () => {
  await openPanel('pages/page');
  const toggle = screen.getByRole('button', { name: 'Collapse Help centre' });
  expect(toggle.textContent).toBe('Collapse');

  fireEvent.click(toggle);

  expect(getState().isCollapsed).toBe(true);
  expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Expand Help centre' }));
  expect(toggle.textContent).toBe('Help centre');
  expect(screen.getByRole('complementary').hasAttribute('inert')).toBe(true);
});

test('UserDocsPanel shows the same doc, scroll position and history after it expands', async () => {
  await openPanel('pages/page');
  fireEvent.click(screen.getByText('Page basics'));
  await screen.findByText('Page basics', { selector: 'h1' });
  const body = document.querySelector('.userdocs-panel__body');
  // jsdom has no layout, so the scroll position is set by hand
  Object.defineProperty(body, 'scrollTop', { value: 80, writable: true });
  fireEvent.click(screen.getByRole('button', { name: 'Collapse Help centre' }));

  fireEvent.click(screen.getByRole('button', { name: 'Expand Help centre' }));

  expect(getState().isCollapsed).toBe(false);
  expect(fetchDocFn).toHaveBeenCalledTimes(2);
  expect(document.querySelector('.userdocs-panel__body')).toBe(body);
  expect(body.scrollTop).toBe(80);
  expect(screen.getByText('Page basics', { selector: 'h1' })).not.toBeNull();
  expect(screen.getByRole('button', { name: 'Back' }).disabled).toBe(false);
});

test('UserDocsPanel moves focus into the panel when something outside it expands it', async () => {
  const outside = document.createElement('button');
  document.body.appendChild(outside);
  await openPanel('pages/page');
  act(() => collapse());
  outside.focus();

  act(() => expand());

  const panel = screen.getByRole('complementary');
  expect(document.activeElement).toBe(panel);
  expect(panel.hasAttribute('inert')).toBe(false);
  outside.remove();
});

test('UserDocsPanel keeps focus on the toggle button when it expands the panel', async () => {
  await openPanel('pages/page');
  const toggle = screen.getByRole('button', { name: 'Collapse Help centre' });
  fireEvent.click(toggle);
  expect(document.activeElement).toBe(toggle);

  fireEvent.click(toggle);

  expect(getState().isCollapsed).toBe(false);
  expect(document.activeElement).toBe(toggle);
  expect(toggle.getAttribute('aria-label')).toBe('Collapse Help centre');
});

test.each([
  ['the close button on its tab', () => {
    fireEvent.click(within(document.querySelector('.userdocs-panel__tab')).getByLabelText('Close Help centre'));
  }],
  ['escape', () => pressEscape(document.activeElement)],
])('UserDocsPanel closes with %s while collapsed, and focus goes back to the button', async (name, closeFn) => {
  const button = document.createElement('button');
  document.body.appendChild(button);
  const unregister = registerButton('form:pages/page', button);
  await openPanel('pages/page', 'form:pages/page');
  act(() => collapse());

  closeFn();

  expect(getState().isOpen).toBe(false);
  expect(document.querySelector('.userdocs-panel')).toBeNull();
  expect(document.activeElement).toBe(button);
  unregister();
  button.remove();
});

test('UserDocsPanel only has a close button on its tab while collapsed', async () => {
  await openPanel('pages/page');
  const tab = document.querySelector('.userdocs-panel__tab');
  expect(within(tab).queryByLabelText('Close Help centre')).toBeNull();

  act(() => collapse());

  expect(within(tab).queryByLabelText('Close Help centre')).not.toBeNull();
});

describe('UserDocsPanel when it covers the whole CMS', () => {
  let coversScreen;
  let cms;
  let content;
  let input;

  beforeEach(() => {
    coversScreen = true;
    // jsdom has no layout or media queries, so the property from the styles is set by hand
    const { getComputedStyle } = window;
    jest.spyOn(window, 'getComputedStyle').mockImplementation((element, ...args) => {
      if (element.classList?.contains('userdocs-panel')) {
        return { getPropertyValue: (name) => (name === '--userdocs-panel-covers-screen' && coversScreen ? '1' : '') };
      }
      return getComputedStyle.call(window, element, ...args);
    });
    // The panel is rendered in its own element next to the rest of the CMS
    cms = document.createElement('div');
    content = document.createElement('div');
    input = document.createElement('input');
    content.appendChild(input);
    cms.appendChild(content);
    document.body.appendChild(cms);
  });

  afterEach(() => {
    act(() => close());
    cms.remove();
    window.getComputedStyle.mockRestore();
  });

  async function openPanelInCms() {
    const holder = document.createElement('div');
    cms.appendChild(holder);
    render(<UserDocsPanel fetchDocFn={fetchDocFn} />, { container: holder });
    act(() => open('pages/page'));
    await screen.findByText('More', { selector: 'h2' });
  }

  function resizeWindow(covers) {
    coversScreen = covers;
    act(() => window.dispatchEvent(new Event('resize')));
  }

  test('makes the rest of the CMS inert, but not the panel', async () => {
    await openPanelInCms();

    expect(content.hasAttribute('inert')).toBe(true);
    expect(document.querySelector('.userdocs-panel').closest('[inert]')).toBeNull();
  });

  test('does not make the CMS inert if the panel does not cover it', async () => {
    coversScreen = false;

    await openPanelInCms();

    expect(content.hasAttribute('inert')).toBe(false);
  });

  test('makes the CMS inert when the window gets narrow, and moves focus out of the CMS', async () => {
    coversScreen = false;
    await openPanelInCms();
    input.focus();

    resizeWindow(true);

    expect(content.hasAttribute('inert')).toBe(true);
    expect(document.activeElement).toBe(screen.getByRole('complementary'));
  });

  test.each([
    ['collapses', () => act(() => collapse())],
    ['closes', () => act(() => close())],
    ['stops covering the CMS', () => resizeWindow(false)],
  ])('lets the CMS be used again when the panel %s', async (name, changeFn) => {
    await openPanelInCms();

    changeFn();

    expect(content.hasAttribute('inert')).toBe(false);
  });

  test('checks again if the panel covers the CMS when it opens again', async () => {
    await openPanelInCms();
    act(() => close());
    coversScreen = false;
    const inertChanges = [];
    const observer = new MutationObserver((records) => inertChanges.push(...records));
    observer.observe(content, { attributeFilter: ['inert'] });

    act(() => open('pages/page'));
    await act(async () => null);
    observer.disconnect();

    expect(inertChanges).toEqual([]);
    expect(content.hasAttribute('inert')).toBe(false);
  });

  test('makes the CMS inert again when the panel expands', async () => {
    await openPanelInCms();
    act(() => collapse());

    act(() => expand());

    expect(content.hasAttribute('inert')).toBe(true);
  });
});

describe('fetchDoc()', () => {
  function failedResponse(status, headers = {}) {
    const error = new Error('Request failed');
    error.response = { status, headers: { get: (name) => headers[name] ?? null } };
    return error;
  }

  beforeEach(() => {
    backend.get.mockReset();
  });

  test('gets the doc as JSON from the panel URL, and keeps it for next time', async () => {
    backend.get.mockResolvedValue({ json: () => Promise.resolve(DOCS['pages/page']) });

    const doc = await fetchDoc('section/release.notes');
    const docAgain = await fetchDoc('section/release.notes');

    expect(doc).toEqual(DOCS['pages/page']);
    expect(docAgain).toBe(doc);
    expect(backend.get).toHaveBeenCalledTimes(1);
    expect(backend.get.mock.calls[0][0]).toBe('http://localhost/admin/user-docs/panel/section/release%2Enotes');
    expect(backend.get.mock.calls[0][1]['X-Requested-With']).toBe('XMLHttpRequest');
  });

  test.each([
    ['404', () => Promise.reject(failedResponse(404)), LOAD_ERRORS.NOT_FOUND],
    [
      '403 for a session that has ended',
      () => Promise.reject(failedResponse(403, { 'X-Reauthenticate': '1' })),
      LOAD_ERRORS.NEEDS_LOGIN,
    ],
    ['403 for no access', () => Promise.reject(failedResponse(403)), LOAD_ERRORS.FORBIDDEN],
    ['500', () => Promise.reject(failedResponse(500)), LOAD_ERRORS.OTHER],
    ['network error', () => Promise.reject(new TypeError('Failed to fetch')), LOAD_ERRORS.OTHER],
    [
      'response that is not JSON',
      () => Promise.resolve({ json: () => Promise.reject(new SyntaxError('Bad JSON')) }),
      LOAD_ERRORS.OTHER,
    ],
  ])('rejects with the reason for a %s', async (name, getResult, expectedReason) => {
    backend.get.mockImplementation(getResult);

    // Each case uses its own slug, because loaded docs are kept
    const error = await fetchDoc(`errors/${name}`).catch((e) => e);

    expect(error).toBeInstanceOf(DocLoadError);
    expect(error.reason).toBe(expectedReason);
  });
});
