/* global describe, test, expect, beforeEach, afterEach, jest, document, window */
import {
  back,
  backToStart,
  close,
  closeIfPathChanged,
  closeIfScreenChanged,
  collapse,
  expand,
  getOpenerElement,
  getState,
  hasHeaderButtonForSlug,
  navigate,
  open,
  registerButton,
  reloadAfterLogin,
  subscribe,
} from '../userDocsStore';

beforeEach(() => {
  close();
  window.history.replaceState({}, '', '/admin/pages/edit/show/1');
});

test('open() shows the doc and remembers the button and CMS path', () => {
  const button = document.createElement('button');
  document.body.appendChild(button);
  const unregister = registerButton('form:pages/page', button);

  open('pages/page', 'form:pages/page');

  expect(getState()).toEqual({
    isOpen: true,
    isCollapsed: false,
    slug: 'pages/page',
    hash: null,
    scrollTop: null,
    history: [],
    openerKey: 'form:pages/page',
    openerPath: '/admin/pages/edit/show/1',
    loginCount: 0,
  });
  expect(getOpenerElement()).toBe(button);
  unregister();
  button.remove();
});

test('open() expands a collapsed panel at the new doc', () => {
  open('a');
  navigate('b');
  collapse();

  open('c');

  expect(getState().isCollapsed).toBe(false);
  expect(getState().slug).toBe('c');
  expect(getState().history).toEqual([]);
});

test('collapse() and expand() keep the doc and history', () => {
  open('a');
  navigate('b', 'heading', 10);

  collapse();
  expect(getState().isCollapsed).toBe(true);

  expand();
  expect(getState()).toMatchObject({
    isOpen: true,
    isCollapsed: false,
    slug: 'b',
    hash: 'heading',
    history: [{ slug: 'a', scrollTop: 10 }],
  });
});

test('collapse() and expand() do nothing when the panel is closed', () => {
  const listener = jest.fn();
  const unsubscribe = subscribe(listener);

  collapse();
  expand();

  expect(getState().isCollapsed).toBe(false);
  expect(listener).not.toHaveBeenCalled();
  unsubscribe();
});

test('getOpenerElement() gets the button that replaced the button that opened the panel', () => {
  const button = document.createElement('button');
  const replacement = document.createElement('button');
  document.body.appendChild(replacement);
  const unregister = registerButton('form:pages/page', button);
  open('pages/page', 'form:pages/page');

  // The replacement registers before the old button is removed
  const unregisterReplacement = registerButton('form:pages/page', replacement);
  unregister();

  expect(getOpenerElement()).toBe(replacement);
  unregisterReplacement();
  replacement.remove();
});

test('getOpenerElement() still gets the button after the panel closes', () => {
  const button = document.createElement('button');
  document.body.appendChild(button);
  const unregister = registerButton('form:pages/page', button);
  open('pages/page', 'form:pages/page');

  close();

  expect(getOpenerElement()).toBe(button);
  unregister();
  button.remove();
});

test('getOpenerElement() ignores a button that is no longer in the page', () => {
  const button = document.createElement('button');
  const unregister = registerButton('form:pages/page', button);
  open('pages/page', 'form:pages/page');

  expect(getOpenerElement()).toBeNull();
  unregister();
});

test('getOpenerElement() ignores a button that was removed', () => {
  const button = document.createElement('button');
  document.body.appendChild(button);
  registerButton('form:pages/page', button)();
  open('pages/page', 'form:pages/page');

  expect(getOpenerElement()).toBeNull();
  button.remove();
});

test('getOpenerElement() is null when no button opened the panel', () => {
  open('pages/page');

  expect(getOpenerElement()).toBeNull();
});

test('navigate() adds the current doc to the history', () => {
  open('pages/page');

  navigate('pages/page_basics', 'userdocs-heading', 120);

  expect(getState().slug).toBe('pages/page_basics');
  expect(getState().hash).toBe('userdocs-heading');
  expect(getState().scrollTop).toBeNull();
  expect(getState().history).toEqual([{ slug: 'pages/page', scrollTop: 120 }]);
});

test('navigate() does nothing when the panel is closed', () => {
  navigate('pages/page_basics');

  expect(getState().isOpen).toBe(false);
  expect(getState().slug).toBeNull();
});

test('back() shows the previous doc at the scroll position it had', () => {
  open('a');
  navigate('b', null, 10);
  navigate('c', 'heading', 20);

  back();

  expect(getState().slug).toBe('b');
  expect(getState().hash).toBeNull();
  expect(getState().scrollTop).toBe(20);
  expect(getState().history).toEqual([{ slug: 'a', scrollTop: 10 }]);
});

test('back() does nothing without history', () => {
  open('a');

  back();

  expect(getState().slug).toBe('a');
});

test('backToStart() shows the doc that the panel was opened at, at the scroll position it had', () => {
  open('a');
  navigate('b', null, 10);
  navigate('c', null, 20);

  backToStart();

  expect(getState().slug).toBe('a');
  expect(getState().scrollTop).toBe(10);
  expect(getState().history).toEqual([]);
});

test('close() resets the state', () => {
  open('a');
  navigate('b');
  collapse();

  close();

  expect(getState().isOpen).toBe(false);
  expect(getState().isCollapsed).toBe(false);
  expect(getState().slug).toBeNull();
  expect(getState().history).toEqual([]);
});

test('subscribe() calls the listener for each change until it is removed', () => {
  const listener = jest.fn();
  const unsubscribe = subscribe(listener);

  open('a');
  navigate('b');
  unsubscribe();
  close();

  expect(listener).toHaveBeenCalledTimes(2);
});

test('closeIfPathChanged() only closes the panel when the CMS URL path changed', () => {
  open('a');

  // Saving a form doesn't change the path
  closeIfPathChanged();
  expect(getState().isOpen).toBe(true);

  window.history.replaceState({}, '', '/admin/pages/edit/show/2');
  closeIfPathChanged();
  expect(getState().isOpen).toBe(false);
});

test('closeIfScreenChanged() keeps the panel open for the button that opened it', () => {
  open('a', 'section:a');
  window.history.replaceState({}, '', '/admin/pages/edit/show/2');

  closeIfScreenChanged('section:a');

  expect(getState().isOpen).toBe(true);
});

test('closeIfScreenChanged() keeps the panel open for another button on the same path', () => {
  open('a', 'section:a');

  closeIfScreenChanged('record:a');

  expect(getState().isOpen).toBe(true);
});

test('closeIfScreenChanged() closes the panel for another button on another path', () => {
  open('a', 'section:a');
  window.history.replaceState({}, '', '/admin/pages/edit/show/2');

  closeIfScreenChanged('record:a');

  expect(getState().isOpen).toBe(false);
});

test('closeIfScreenChanged() closes the panel on another path when the screen has no button', () => {
  open('a', 'section:a');
  window.history.replaceState({}, '', '/admin/pages/edit/show/2');

  closeIfScreenChanged(null);

  expect(getState().isOpen).toBe(false);
});

test('reloadAfterLogin() counts logins while the panel is open', () => {
  reloadAfterLogin();
  expect(getState().loginCount).toBe(0);

  open('a');
  reloadAfterLogin();
  reloadAfterLogin();

  expect(getState().loginCount).toBe(2);
});

describe('hasHeaderButtonForSlug()', () => {
  const unregisterFunctions = [];
  const register = (key, slug, isFormButton) => {
    unregisterFunctions.push(registerButton(key, document.createElement('button'), slug, isFormButton));
    return unregisterFunctions[unregisterFunctions.length - 1];
  };

  afterEach(() => {
    unregisterFunctions.splice(0).forEach((unregister) => unregister());
  });

  test('is true for a registered button that is not a form button', () => {
    register('section:doc', 'doc', false);

    expect(hasHeaderButtonForSlug('doc')).toBe(true);
  });

  test('is false for a form button', () => {
    register('form:doc', 'doc', true);

    expect(hasHeaderButtonForSlug('doc')).toBe(false);
  });

  test.each([
    ['another slug', 'other'],
    ['a missing slug', undefined],
  ])('is false for %s', (name, slug) => {
    register('section:doc', 'doc', false);

    expect(hasHeaderButtonForSlug(slug)).toBe(false);
  });

  test('is false after the header button unregisters', () => {
    const unregister = register('section:doc', 'doc', false);
    unregister();

    expect(hasHeaderButtonForSlug('doc')).toBe(false);
  });
});

test('registerButton() notifies subscribers when a button registers and unregisters', () => {
  const listener = jest.fn();
  const unsubscribe = subscribe(listener);

  const unregister = registerButton('section:doc', document.createElement('button'), 'doc', false);
  expect(listener).toHaveBeenCalledTimes(1);
  unregister();
  expect(listener).toHaveBeenCalledTimes(2);
  unsubscribe();
});

test('getOpenerElement() returns the registered element of the button that opened the panel', () => {
  const button = document.createElement('button');
  document.body.appendChild(button);
  const unregister = registerButton('section:doc', button, 'doc', false);

  open('doc', 'section:doc');

  expect(getOpenerElement()).toBe(button);
  unregister();
  button.remove();
});
