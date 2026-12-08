import Config from 'lib/Config';

const SECTION_KEY = 'SilverStripe\\UserDocs\\Admin\\UserDocsAdmin';

/**
 * Get the config of the user docs section from the CMS client config.
 *
 * @returns {object}
 */
export function getSectionConfig() {
  return Config.getSection(SECTION_KEY) || {};
}

/**
 * Get the URLs of the user docs section from the CMS client config.
 *
 * @returns {{docsUrl: string, panelUrl: string}}
 */
export function getSectionUrls() {
  const section = getSectionConfig();
  return {
    docsUrl: section.docsUrl,
    panelUrl: section.panelUrl,
  };
}

/**
 * Encode each segment of a slug so it can be used in a URL, in the same way as UserDocsManifest::encodeSlug().
 *
 * @param {string} slug
 * @returns {string}
 */
export function encodeSlug(slug) {
  return slug
    .split('/')
    .map((segment) => (
      (segment === '.' || segment === '..')
        ? segment
        : encodeURIComponent(segment).replace(/\./g, '%2E')
    ))
    .join('/');
}

/**
 * Get the doc that a URL goes to, if it's a URL of a doc in the user docs section.
 *
 * @param {URL} url
 * @param {string} docsUrl The absolute URL that doc slugs are relative to
 * @returns {{slug: string, hash: string|null}|null}
 */
export function getDocTarget(url, docsUrl) {
  if (!docsUrl) {
    return null;
  }
  // Only URLs in the user docs section go to docs
  const docsBase = new URL(docsUrl);
  const prefix = `${docsBase.pathname.replace(/\/$/, '')}/`;
  if (url.origin !== docsBase.origin || !url.pathname.startsWith(prefix)) {
    return null;
  }
  // Get the slug and the heading from the rest of the URL
  const path = url.pathname.slice(prefix.length);
  if (path === '') {
    return null;
  }
  try {
    // Slugs are in the composed (NFC) form, the same as in UserDocsManifest
    const slug = path.split('/').map(decodeURIComponent).join('/').normalize('NFC');
    const hash = url.hash.length > 1 ? decodeURIComponent(url.hash.slice(1)) : null;
    return { slug, hash };
  } catch (e) {
    // The URL has an invalid escape sequence, so it can't be a doc
    return null;
  }
}

/**
 * Get the slug of the main doc for the admin screen at a path, if the screen lists records.
 * Each section gives the slugs for its URLs in its client config. Only exact URLs match,
 * so screens for a record in the section don't match.
 *
 * @param {object[]} sections The client config of all admin sections
 * @param {string} baseUrl The base URL path of the site, for example "/" or "/subfolder/"
 * @param {string} pathname The path of the current URL
 * @returns {string|null}
 */
export function getSectionSlug(sections, baseUrl, pathname) {
  if (!pathname.startsWith(baseUrl)) {
    return null;
  }
  const relativePath = pathname.slice(baseUrl.length).replace(/^\/+|\/+$/g, '');
  const section = sections.find((sectionConfig) => (
    sectionConfig.userDocsSlugs && Object.hasOwn(sectionConfig.userDocsSlugs, relativePath)
  ));
  return section ? section.userDocsSlugs[relativePath] : null;
}

/**
 * Get the slug of the main doc for the main screen of an admin section, from its userDocsSlugs config.
 *
 * @param {string} sectionKey The key of the section in the CMS client config
 * @returns {string|null} The slug, or null if the section has no doc for its main screen
 */
export function getSectionMainSlug(sectionKey) {
  const section = Config.getSection(sectionKey);
  const slugs = section?.userDocsSlugs;
  if (!slugs || !section.url || !Object.hasOwn(slugs, section.url)) {
    return null;
  }
  return slugs[section.url];
}

/**
 * Get the slug of the main doc for the records of an admin section, from its userDocsRecordSlug config.
 *
 * @param {string} sectionKey The key of the section in the CMS client config
 * @returns {string|null} The slug, or null if the section has no doc for its records
 */
export function getSectionRecordSlug(sectionKey) {
  return Config.getSection(sectionKey)?.userDocsRecordSlug || null;
}
