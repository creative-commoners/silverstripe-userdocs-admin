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
