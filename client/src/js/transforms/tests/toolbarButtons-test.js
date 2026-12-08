/* global jest, test, expect, describe, beforeEach, afterEach */
import React from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import { assetAdminToolbarButton, campaignAdminToolbarButton } from '../toolbarButtons';
import { getSectionMainSlug, getSectionRecordSlug } from '../../lib/docUrls';
import { close, getState, open } from '../../state/userDocsStore';

jest.mock('lib/Config', () => ({
  getSection: () => ({ menuTitle: 'Help centre' }),
}));

jest.mock('../../lib/docUrls', () => ({
  ...jest.requireActual('../../lib/docUrls'),
  getSectionMainSlug: jest.fn(),
  getSectionRecordSlug: jest.fn(),
}));

const Original = (props) => <div data-testid="original">{JSON.stringify(props)}</div>;

const getOriginalProps = () => JSON.parse(screen.getByTestId('original').textContent);

// Click the help button, and get the doc and button key that the panel opened with
const clickButton = () => {
  fireEvent.click(screen.getByRole('button', { name: 'Help centre' }));
  const { slug, openerKey } = getState();
  return { slug, openerKey };
};

const expectButtonBeforeOriginal = () => {
  expect(screen.getByRole('button').nextElementSibling).toBe(screen.getByTestId('original'));
};

beforeEach(() => {
  jest.clearAllMocks();
  const mainSlugs = {
    'SilverStripe\\AssetAdmin\\Controller\\AssetAdmin': 'files/doc',
    'SilverStripe\\CampaignAdmin\\CampaignAdmin': 'campaigns/doc',
  };
  const recordSlugs = {
    'SilverStripe\\CampaignAdmin\\CampaignAdmin': 'changeset/doc',
  };
  getSectionMainSlug.mockImplementation((key) => mainSlugs[key] || null);
  getSectionRecordSlug.mockImplementation((key) => recordSlugs[key] || null);
});

afterEach(() => {
  close();
});

describe('assetAdminToolbarButton()', () => {
  const Wrapped = assetAdminToolbarButton(Original);

  test('adds a button that opens the main doc of the section in the admin', () => {
    render(<Wrapped type="admin" folderId={3} />);

    expect(clickButton()).toEqual({ slug: 'files/doc', openerKey: 'section:files/doc' });
    expect(getOriginalProps()).toEqual({ type: 'admin', folderId: 3 });
  });

  test('adds the button before the original component', () => {
    render(<Wrapped type="admin" folderId={3} />);

    expectButtonBeforeOriginal();
  });

  test('does not add the button if there is no slug', () => {
    getSectionMainSlug.mockReturnValue(null);
    render(<Wrapped type="admin" folderId={3} />);

    expect(screen.queryByRole('button')).toBeNull();
    expect(getOriginalProps()).toEqual({ type: 'admin', folderId: 3 });
  });

  test('does not add the button in the insert media modal', () => {
    render(<Wrapped type="insert-media" folderId={3} />);

    expect(screen.queryByRole('button')).toBeNull();
    expect(getOriginalProps()).toEqual({ type: 'insert-media', folderId: 3 });
  });

  test('keeps the panel open when the user goes to another folder', () => {
    const { rerender } = render(<Wrapped type="admin" folderId={3} />);
    clickButton();

    rerender(<Wrapped type="admin" folderId={4} />);

    expect(getState().isOpen).toBe(true);
  });

  test('does not close a panel that was opened outside the insert media modal', () => {
    open('pages/page', 'form:pages/page');

    render(<Wrapped type="insert-media" folderId={3} />);

    expect(getState().isOpen).toBe(true);
  });
});

describe('campaignAdminToolbarButton()', () => {
  const Wrapped = campaignAdminToolbarButton(Original);

  test.each(['index', 'create'])('opens the main doc of the section for the %s view', (view) => {
    render(<Wrapped view={view} />);

    expect(clickButton()).toEqual({ slug: 'campaigns/doc', openerKey: 'section:campaigns/doc' });
    expect(getOriginalProps()).toEqual({ view });
  });

  test.each(['show', 'edit'])('opens the doc for the records of the section for the %s view', (view) => {
    render(<Wrapped view={view} campaignId={5} />);

    expect(clickButton()).toEqual({ slug: 'changeset/doc', openerKey: 'record:changeset/doc' });
    expect(getOriginalProps()).toEqual({ view, campaignId: 5 });
  });

  test('adds the button before the original component', () => {
    render(<Wrapped view="index" />);

    expectButtonBeforeOriginal();
  });

  test('does not add the button for the index view if there is no main slug', () => {
    getSectionMainSlug.mockReturnValue(null);
    render(<Wrapped view="index" />);

    expect(screen.queryByRole('button')).toBeNull();
    expect(getOriginalProps()).toEqual({ view: 'index' });
  });

  test('does not add the button for the show view if there is no record slug', () => {
    getSectionRecordSlug.mockReturnValue(null);
    render(<Wrapped view="show" />);

    expect(screen.queryByRole('button')).toBeNull();
    expect(getOriginalProps()).toEqual({ view: 'show' });
  });

  test('closes a panel that another button opened when the toolbar is shown', () => {
    open('pages/page', 'form:pages/page');

    render(<Wrapped view="index" />);

    expect(getState().isOpen).toBe(false);
  });

  test('closes the panel when the user goes from the list to a campaign', () => {
    const { rerender } = render(<Wrapped view="index" />);
    clickButton();

    rerender(<Wrapped view="show" campaignId={5} />);

    expect(getState().isOpen).toBe(false);
  });

  test('keeps the panel open when the user goes from showing a campaign to editing it', () => {
    const { rerender } = render(<Wrapped view="show" campaignId={5} />);
    clickButton();

    rerender(<Wrapped view="edit" campaignId={5} />);

    expect(getState().isOpen).toBe(true);
  });

  test('closes the panel when the user goes to a view with no doc', () => {
    const { rerender } = render(<Wrapped view="show" campaignId={5} />);
    clickButton();
    getSectionMainSlug.mockReturnValue(null);

    rerender(<Wrapped view="index" />);

    expect(getState().isOpen).toBe(false);
  });

  test('does not add the button or close the panel for an unknown view', () => {
    open('pages/page', 'form:pages/page');

    render(<Wrapped view="other" />);

    expect(screen.queryByRole('button')).toBeNull();
    expect(getOriginalProps()).toEqual({ view: 'other' });
    expect(getState().isOpen).toBe(true);
  });
});
