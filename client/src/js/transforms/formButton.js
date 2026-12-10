import React, { useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import UserDocsButton from '../components/UserDocsButton/UserDocsButton';
import { hasHeaderButtonForSlug, subscribe } from '../state/userDocsStore';

/**
 * Check if the form that holds the element is inside another element for the same doc.
 * The form and the elements around it have a doc if they have a "data-userdocs-slug".
 *
 * @param {HTMLElement} element An element inside the form
 * @param {string} slug
 * @returns {boolean}
 */
function isInFormForSameDoc(element, slug) {
  const ownForm = element.closest('[data-userdocs-slug]');
  let parentForm = ownForm?.parentElement?.closest('[data-userdocs-slug]');
  while (parentForm) {
    if (parentForm.getAttribute('data-userdocs-slug') === slug) {
      return true;
    }
    parentForm = parentForm.parentElement?.closest('[data-userdocs-slug]');
  }
  return false;
}

/**
 * Add the help button to a form that has a doc. The form has a doc if its attributes have a "data-userdocs-slug".
 * The button is on its own row, before the original `afterMessages`.
 * The form ID is in the button key, so that each form has its own button.
 * The form has no button if the screen has a toolbar or header button for the same doc,
 * or if the form is inside another form for the same doc.
 */
export const formButton = (Form) => (props) => {
  const slug = props.attributes?.['data-userdocs-slug'];
  const id = props.attributes?.id;
  const hasHeaderButton = useSyncExternalStore(subscribe, () => hasHeaderButtonForSlug(slug));
  const holderRef = useRef(null);
  // The slug that a parent form has the same doc for. It's a slug, not a flag, so a new slug is checked again.
  const [parentFormSlug, setParentFormSlug] = useState(null);

  // Check each time the button can appear, before the browser paints, so that the button doesn't flash
  useLayoutEffect(() => {
    if (holderRef.current && isInFormForSameDoc(holderRef.current, slug)) {
      setParentFormSlug(slug);
    }
  }, [slug, id, hasHeaderButton]);

  if (!slug || !id || hasHeaderButton || parentFormSlug === slug) {
    return <Form {...props} />;
  }
  const afterMessages = (
    <>
      <div className="userdocs-form-button-holder" ref={holderRef}>
        <UserDocsButton slug={slug} buttonKey={`${id}:${slug}`} isFormButton />
      </div>
      {props.afterMessages}
    </>
  );
  return <Form {...props} afterMessages={afterMessages} />;
};
