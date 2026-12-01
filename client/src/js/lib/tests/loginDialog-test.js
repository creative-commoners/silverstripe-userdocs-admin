/* global jest, test, expect, afterEach */
import jQuery from 'jquery';
import { showLoginDialog } from '../loginDialog';

afterEach(() => {
  delete jQuery.fn.entwine;
});

test('showLoginDialog() shows the CMS login dialog', () => {
  const cmsShowLoginDialog = jest.fn();
  jQuery.fn.entwine = jest.fn(() => ({ showLoginDialog: cmsShowLoginDialog }));

  showLoginDialog();

  expect(jQuery.fn.entwine).toHaveBeenCalledWith('ss');
  expect(cmsShowLoginDialog).toHaveBeenCalledTimes(1);
});

test('showLoginDialog() does nothing outside the CMS', () => {
  expect(() => showLoginDialog()).not.toThrow();
});
