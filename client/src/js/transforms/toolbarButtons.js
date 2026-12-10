import React, { useEffect } from 'react';
import UserDocsButton from '../components/UserDocsButton/UserDocsButton';
import { getSectionMainSlug, getSectionRecordSlug } from '../lib/docUrls';
import { closeIfScreenChanged } from '../state/userDocsStore';

const ASSET_ADMIN_KEY = 'SilverStripe\\AssetAdmin\\Controller\\AssetAdmin';
const CAMPAIGN_ADMIN_KEY = 'SilverStripe\\CampaignAdmin\\CampaignAdmin';

/**
 * Render the original toolbar actions. If there is a slug, render the help button before them.
 * The section changes screens without a full page load, so the panel closes here when the URL changes,
 * unless this toolbar's button opened it.
 *
 * @param {object} props
 * @param {Function} props.Component The original toolbar actions component
 * @param {object} props.componentProps The props of the original component
 * @param {string|null} props.slug The slug of the doc to open. If it is null, there is no button.
 * @param {string} props.buttonType Either "section" or "record". This is the first part of the button key.
 */
const ToolbarWithButton = ({ Component, componentProps, slug, buttonType }) => {
  const buttonKey = slug ? `${buttonType}:${slug}` : null;
  // The section re-renders the toolbar when its URL changes, so the check runs again then
  const { pathname } = window.location;

  useEffect(() => {
    closeIfScreenChanged(buttonKey);
  }, [buttonKey, pathname]);

  if (!buttonKey) {
    return <Component {...componentProps} />;
  }
  return (
    <>
      <UserDocsButton slug={slug} buttonKey={buttonKey} />
      <Component {...componentProps} />
    </>
  );
};

/**
 * Add the help button for the main doc of the asset admin to its toolbar.
 * The button is not added when the asset admin is in the insert media modal.
 */
export const assetAdminToolbarButton = (Component) => (props) => {
  if (props.type !== 'admin') {
    return <Component {...props} />;
  }
  return (
    <ToolbarWithButton
      Component={Component}
      componentProps={props}
      slug={getSectionMainSlug(ASSET_ADMIN_KEY)}
      buttonType="section"
    />
  );
};

/**
 * Add the help button to the campaign admin toolbars.
 * The list and create views get the main doc of the section. The show and edit views get the main doc for ChangeSet.
 */
export const campaignAdminToolbarButton = (Component) => (props) => {
  let slug;
  let buttonType;
  switch (props.view) {
    case 'index':
    case 'create':
      slug = getSectionMainSlug(CAMPAIGN_ADMIN_KEY);
      buttonType = 'section';
      break;
    case 'show':
    case 'edit':
      slug = getSectionRecordSlug(CAMPAIGN_ADMIN_KEY);
      buttonType = 'record';
      break;
    default:
      return <Component {...props} />;
  }
  return (
    <ToolbarWithButton
      Component={Component}
      componentProps={props}
      slug={slug}
      buttonType={buttonType}
    />
  );
};
