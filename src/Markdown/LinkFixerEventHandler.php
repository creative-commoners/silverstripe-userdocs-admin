<?php

namespace SilverStripe\UserDocs\Markdown;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\UserDocs\Admin\UserDocsManifest;

/**
 * Fixes relative links to markdown files by turning them into the correct slug.
 */
class LinkFixerEventHandler
{
    use Injectable;

    /**
     * Matches URLs with a scheme (e.g. https:, mailto:, tel:) and protocol-relative URLs
     */
    public const EXTERNAL_URL_PATTERN = '#^([a-z][a-z0-9+.-]*:|//)#i';

    /**
     * Matches a link to a markdown file with an optional anchor
     */
    public const DOC_LINK_PATTERN = '@^(?<path>.*\.md)(?<anchor>#[^/]*)?$@';

    /**
     * Update the URLs of all relative markdown links in the parsed document.
     */
    public function onDocumentParsed(DocumentParsedEvent $event): void
    {
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof Link) {
                $url = $node->getUrl();

                // Skip empty URLs, URLs with a scheme and protocol-relative URLs
                if (empty($url) || preg_match(static::EXTERNAL_URL_PATTERN, $url)) {
                    continue;
                }

                if (preg_match(static::DOC_LINK_PATTERN, $url, $matches)) {
                    // Convert file reference to slug. The URL is encoded, but the slug is made from the file name.
                    $slug = UserDocsManifest::singleton()->getSlugForPath(rawurldecode($matches['path']));
                    // Add back anchor if present
                    $node->setUrl(UserDocsManifest::encodeSlug($slug) . ($matches['anchor'] ?? ''));
                }
            }
        }
    }
}
