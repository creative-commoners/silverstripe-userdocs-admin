import React, { useLayoutEffect, useRef, useSyncExternalStore } from 'react';
import PropTypes from 'prop-types';
import { close, expand, getState, open, registerButton, subscribe } from '../../state/userDocsStore';
import { PANEL_ID } from '../UserDocsPanel/UserDocsPanel';
import { getSectionConfig } from '../../lib/docUrls';

/**
 * A button that opens the in-context docs panel at the given doc.
 * If this button opened the panel, it expands the panel if it's collapsed, and closes it if it's expanded.
 */
const UserDocsButton = ({ slug, buttonKey, isFormButton = false }) => {
  const { isOpen, isCollapsed, openerKey } = useSyncExternalStore(subscribe, getState);
  const buttonRef = useRef(null);
  const isOpener = isOpen && openerKey === buttonKey;
  const isExpanded = isOpener && !isCollapsed;

  // Let focus come back to this button when the panel closes, if this button opened it.
  // Forms read the registered buttons, so register before the browser paints.
  useLayoutEffect(
    () => registerButton(buttonKey, buttonRef.current, slug, isFormButton),
    [buttonKey, slug, isFormButton]
  );
  // Use the same label as the user docs section in the CMS menu
  const label = getSectionConfig().menuTitle;

  const handleClick = () => {
    if (isExpanded) {
      close();
    } else if (isOpener) {
      expand();
    } else {
      open(slug, buttonKey);
    }
  };

  return (
    <button
      ref={buttonRef}
      type="button"
      className="btn btn-secondary btn--no-text btn--icon-large font-icon-help-circled userdocs-button"
      onClick={handleClick}
      aria-expanded={isExpanded}
      aria-controls={isExpanded ? PANEL_ID : undefined}
      aria-label={label}
      title={label}
    />
  );
};

UserDocsButton.propTypes = {
  slug: PropTypes.string.isRequired,
  // Must be the same each time the button is rendered in the same place, and different for each place
  buttonKey: PropTypes.string.isRequired,
  // True if the button is in a form. A form button gives way to a toolbar or header button for the same doc.
  isFormButton: PropTypes.bool,
};

export default UserDocsButton;
