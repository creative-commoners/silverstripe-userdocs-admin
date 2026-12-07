/* global document */

// Inert content is not announced, so live regions such as toasts are not made inert
const LIVE_REGION_SELECTOR = '[aria-live]:not([aria-live="off"]), [role="alert"], [role="status"], [role="log"]';

/**
 * Add the element to the list of elements to make inert.
 * If the element contains a live region, its children are added instead, so the live region is not made inert.
 *
 * @param {HTMLElement} element
 * @param {HTMLElement[]} elements
 */
function addElementOutside(element, elements) {
  if (element.hasAttribute('inert') || element.matches(LIVE_REGION_SELECTOR)) {
    return;
  }
  if (element.querySelector(LIVE_REGION_SELECTOR)) {
    for (const child of element.children) {
      addElementOutside(child, elements);
    }
    return;
  }
  elements.push(element);
}

/**
 * Get the elements to make inert so that only the given element can be used.
 * These are the siblings of the element and of each of its ancestors, up to the body.
 * Elements that are already inert are not included, so they stay inert when the others are restored.
 * Live regions are not included, so they are still announced.
 *
 * Elements that are added to the page later are not included. This lets CMS dialogs,
 * which are added to the end of the body when they open, still be used.
 *
 * @param {HTMLElement} element
 * @returns {HTMLElement[]}
 */
export function getElementsOutside(element) {
  const elements = [];
  if (!document.body.contains(element)) {
    return elements;
  }
  let current = element;
  while (current !== document.body) {
    for (const sibling of current.parentElement.children) {
      if (sibling !== current) {
        addElementOutside(sibling, elements);
      }
    }
    current = current.parentElement;
  }
  return elements;
}

/**
 * Make the given elements inert, or make them not inert.
 *
 * @param {HTMLElement[]} elements
 * @param {boolean} isInert
 */
export function setInert(elements, isInert) {
  for (const element of elements) {
    element.toggleAttribute('inert', isInert);
  }
}
