/* global test, expect, describe */
import { encodeSlug, getDocTarget, getSectionSlug } from '../docUrls';

const DOCS_URL = 'http://localhost/admin/user-docs/docs';

describe('encodeSlug()', () => {
  test.each([
    ['plain slug', 'pages/page_basics', 'pages/page_basics'],
    ['special characters', 'section/c# & 100%', 'section/c%23%20%26%20100%25'],
    ['dots', 'section/release.notes', 'section/release%2Enotes'],
    ['non-ASCII', 'section/été', 'section/%C3%A9t%C3%A9'],
  ])('%s', (name, slug, expected) => {
    expect(encodeSlug(slug)).toBe(expected);
  });
});

describe('getDocTarget()', () => {
  test.each([
    ['doc URL', 'http://localhost/admin/user-docs/docs/pages/page', { slug: 'pages/page', hash: null }],
    ['doc URL with a heading', 'http://localhost/admin/user-docs/docs/pages/page#userdocs-intro', { slug: 'pages/page', hash: 'userdocs-intro' }],
    ['encoded slug', 'http://localhost/admin/user-docs/docs/section/release%2Enotes', { slug: 'section/release.notes', hash: null }],
    ['decomposed accent', 'http://localhost/admin/user-docs/docs/section/e%CC%81te%CC%81', { slug: 'section/été', hash: null }],
    ['docs URL without a slug', 'http://localhost/admin/user-docs/docs/', null],
    ['other CMS URL', 'http://localhost/admin/pages', null],
    ['URL that only starts with the docs path', 'http://localhost/admin/user-docs/docsextra/page', null],
    ['other site', 'https://example.com/admin/user-docs/docs/pages/page', null],
    ['invalid escape sequence', 'http://localhost/admin/user-docs/docs/pages/%E0%A4%A', null],
  ])('%s', (name, url, expected) => {
    expect(getDocTarget(new URL(url), DOCS_URL)).toEqual(expected);
  });

  test('no docs URL', () => {
    expect(getDocTarget(new URL(`${DOCS_URL}/pages/page`), undefined)).toBeNull();
  });
});

describe('getSectionSlug()', () => {
  const sections = [
    { name: 'PagesAdmin', url: 'admin/pages' },
    { name: 'SecurityAdmin', url: 'admin/security', userDocsSlugs: { 'admin/security': 'security/users', 'admin/security/groups': 'security/groups' } },
  ];

  test.each([
    ['section URL', '/', '/admin/security', 'security/users'],
    ['tab URL', '/', '/admin/security/groups', 'security/groups'],
    ['trailing slash', '/', '/admin/security/groups/', 'security/groups'],
    ['site in a subfolder', '/subfolder/', '/subfolder/admin/security', 'security/users'],
    ['URL for a record in the section', '/', '/admin/security/groups/EditForm/field/groups/item/1', null],
    ['URL that only starts with a section URL', '/', '/admin/securityextra', null],
    ['section without docs', '/', '/admin/pages', null],
    ['URL outside the site subfolder', '/subfolder/', '/admin/security', null],
    ['key that is a property of all objects', '/', '/constructor', null],
  ])('%s', (name, baseUrl, pathname, expected) => {
    expect(getSectionSlug(sections, baseUrl, pathname)).toBe(expected);
  });
});
