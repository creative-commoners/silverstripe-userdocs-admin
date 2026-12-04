/* global document, test, expect, beforeEach */
import { getElementsOutside, setInert } from '../inertOutside';

beforeEach(() => {
  document.body.innerHTML = `
    <a id="skip-link" href="#main">Skip</a>
    <div id="container">
      <nav id="cms-menu"></nav>
      <main id="main">
        <div id="content"></div>
        <div id="menu"><button id="close">Close</button></div>
        <div id="already-inert" inert></div>
      </main>
    </div>
  `;
});

function ids(elements) {
  return elements.map((element) => element.id);
}

test('getElementsOutside() gets the siblings of the element and of its ancestors', () => {
  const elements = getElementsOutside(document.getElementById('menu'));

  expect(ids(elements)).toEqual(['content', 'cms-menu', 'skip-link']);
});

test('getElementsOutside() leaves out live regions so they are still announced', () => {
  document.body.insertAdjacentHTML('beforeend', `
    <div id="log" role="log" aria-live="assertive"></div>
    <div id="status" role="status"></div>
    <div id="alert" role="alert"></div>
    <div id="not-live" aria-live="off"></div>
    <div id="toasts-container">
      <div id="toasts" aria-live="polite"><button>Dismiss</button></div>
      <div id="toasts-sibling"></div>
    </div>
  `);

  const elements = getElementsOutside(document.getElementById('menu'));

  expect(ids(elements)).toEqual(['content', 'cms-menu', 'skip-link', 'not-live', 'toasts-sibling']);
});

test('getElementsOutside() gets nothing for an element that is not on the page', () => {
  const element = document.createElement('div');
  document.createElement('div').appendChild(element);

  expect(getElementsOutside(element)).toEqual([]);
});

test('setInert() makes elements inert and then not inert', () => {
  const elements = getElementsOutside(document.getElementById('menu'));

  setInert(elements, true);
  expect(ids(Array.from(document.querySelectorAll('[inert]')))).toEqual(
    ['skip-link', 'cms-menu', 'content', 'already-inert']
  );

  setInert(elements, false);
  expect(ids(Array.from(document.querySelectorAll('[inert]')))).toEqual(['already-inert']);
});
