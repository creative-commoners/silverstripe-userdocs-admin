/* global jest, test, expect, afterEach */
import React from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import UserDocsButton from '../UserDocsButton';
import { close, collapse, getOpenerElement, getState, hasHeaderButtonForSlug, open } from '../../../state/userDocsStore';

jest.mock('lib/Config', () => ({
  getSection: () => ({
    menuTitle: 'Help centre',
  }),
}));

afterEach(() => {
  act(() => close());
});

test('UserDocsButton opens the panel at its doc', () => {
  render(<UserDocsButton slug="pages/page" buttonKey="form:pages/page" />);
  const button = screen.getByRole('button');
  expect(button.getAttribute('aria-expanded')).toBe('false');

  fireEvent.click(button);

  expect(getState().isOpen).toBe(true);
  expect(getState().slug).toBe('pages/page');
  expect(getOpenerElement()).toBe(button);
  expect(button.getAttribute('aria-expanded')).toBe('true');
  expect(button.getAttribute('aria-controls')).toBe('userdocs-panel');
});

test('UserDocsButton closes the panel if it opened it', () => {
  render(<UserDocsButton slug="pages/page" buttonKey="form:pages/page" />);
  const button = screen.getByRole('button');
  fireEvent.click(button);

  fireEvent.click(button);

  expect(getState().isOpen).toBe(false);
  expect(button.getAttribute('aria-expanded')).toBe('false');
});

test('UserDocsButton opens its own doc if another button opened the panel', () => {
  render(<UserDocsButton slug="pages/page" buttonKey="form:pages/page" />);
  act(() => open('blocks/block_basics'));
  const button = screen.getByRole('button');
  expect(button.getAttribute('aria-expanded')).toBe('false');

  fireEvent.click(button);

  expect(getState().slug).toBe('pages/page');
  expect(button.getAttribute('aria-expanded')).toBe('true');
});

test('UserDocsButton is not expanded if another button for the same doc opened the panel', () => {
  render(
    <>
      <UserDocsButton slug="pages/page" buttonKey="first" />
      <UserDocsButton slug="pages/page" buttonKey="second" />
    </>
  );
  const [first, second] = screen.getAllByRole('button');

  fireEvent.click(second);

  expect(first.getAttribute('aria-expanded')).toBe('false');
  expect(second.getAttribute('aria-expanded')).toBe('true');
  expect(getOpenerElement()).toBe(second);
});

test('UserDocsButton that replaces the button that opened the panel is the opener', () => {
  const { unmount } = render(<UserDocsButton slug="pages/page" buttonKey="form:pages/page" />);
  fireEvent.click(screen.getByRole('button'));
  unmount();

  render(<UserDocsButton slug="pages/page" buttonKey="form:pages/page" />);
  const replacement = screen.getByRole('button');

  expect(replacement.getAttribute('aria-expanded')).toBe('true');
  expect(getOpenerElement()).toBe(replacement);
});

test('UserDocsButton has the same label as the user docs section in the CMS menu', () => {
  render(<UserDocsButton slug="pages/page" buttonKey="form:pages/page" />);
  const button = screen.getByRole('button', { name: 'Help centre' });

  expect(button.getAttribute('title')).toBe('Help centre');
});

test('UserDocsButton expands the panel if it opened it and the panel is collapsed', () => {
  render(<UserDocsButton slug="pages/page" buttonKey="form:pages/page" />);
  const button = screen.getByRole('button');
  fireEvent.click(button);
  act(() => collapse());
  expect(button.getAttribute('aria-expanded')).toBe('false');

  fireEvent.click(button);

  expect(getState().isOpen).toBe(true);
  expect(getState().isCollapsed).toBe(false);
  expect(button.getAttribute('aria-expanded')).toBe('true');
});

test('UserDocsButton opens its own doc expanded if another button opened the panel and it is collapsed', () => {
  render(<UserDocsButton slug="pages/page" buttonKey="form:pages/page" />);
  act(() => open('blocks/block_basics', 'other'));
  act(() => collapse());

  fireEvent.click(screen.getByRole('button'));

  expect(getState().slug).toBe('pages/page');
  expect(getState().isCollapsed).toBe(false);
  expect(screen.getByRole('button').getAttribute('aria-expanded')).toBe('true');
});

test('UserDocsButton counts as a header button for its doc until it unmounts', () => {
  const { unmount } = render(<UserDocsButton slug="pages/page" buttonKey="section:pages/page" />);
  expect(hasHeaderButtonForSlug('pages/page')).toBe(true);

  unmount();

  expect(hasHeaderButtonForSlug('pages/page')).toBe(false);
});

test('UserDocsButton does not count as a header button if it is a form button', () => {
  render(<UserDocsButton slug="pages/page" buttonKey="form:pages/page" isFormButton />);

  expect(hasHeaderButtonForSlug('pages/page')).toBe(false);
});

test('UserDocsButton registers its new doc when the slug changes', () => {
  const { rerender } = render(<UserDocsButton slug="pages/page" buttonKey="section:key" />);

  rerender(<UserDocsButton slug="pages/other" buttonKey="section:key" />);

  expect(hasHeaderButtonForSlug('pages/page')).toBe(false);
  expect(hasHeaderButtonForSlug('pages/other')).toBe(true);
});
