<?php

namespace SilverStripe\UserDocs\Admin;

use BadMethodCallException;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\MarkdownConverter;
use Override;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\HTTPResponse_Exception;
use SilverStripe\Control\HTTPStreamResponse;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\i18n\i18n;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\List\PaginatedList;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\UserDocs\Markdown\BaseUrlMarkdownExtension;
use SilverStripe\UserDocs\Markdown\Breadcrumbs\BreadcrumbsExtension;
use SilverStripe\UserDocs\Markdown\ExtensionDocAssembler;
use SilverStripe\UserDocs\Markdown\RelatedDocsExtension;
use SilverStripe\UserDocs\Markdown\MissingDocLinkEventHandler;
use SilverStripe\UserDocs\Search\SearchForm;
use SilverStripe\UserDocs\Search\SearchIndex;

/**
 * CMS admin section which displays user documentation.
 */
class UserDocsAdmin extends LeftAndMain
{
    private static string $url_segment = 'user-docs';

    private static string $menu_title = 'User docs';

    private static string $menu_icon_class = 'font-icon-help-circled';

    private static int $menu_priority = -999;

    private static string|array $required_permission_codes = [
        'CMS_ACCESS',
    ];

    /**
     * Number of results per page when searching user docs.
     * Set to 0 to disable pagination.
     */
    private static int $search_results_per_page = 20;

    private static array $allowed_actions = [
        'treeview',
        'docs',
        'panel',
        'image',
        'getSearchForm',
        'initIndex',
    ];

    private static array $url_handlers = [
        'treeview/$Slug' => 'treeview',
        'docs/$*' => 'docs',
        'GET panel/$*' => 'panel',
        'GET SearchForm' => 'getSearchForm',
    ];

    private static array $casting = [
        'SearchQueryRecommendationLink' => 'HTMLText',
    ];

    private ?string $currentDocSlug = null;

    #[Override]
    public function init()
    {
        parent::init();
        $manifest = UserDocsManifest::singleton();
        $manifest->init();
    }

    #[Override]
    public function getClientConfig(): array
    {
        $this->beforeExtending('updateClientConfig', function (array &$clientConfig): void {
            // Used by the in-context docs panel and its buttons in other admin sections
            $clientConfig['docsUrl'] = Director::absoluteURL($this->Link('docs'));
            $clientConfig['panelUrl'] = Director::absoluteURL($this->Link('panel'));
            $clientConfig['menuTitle'] = static::menu_title();
        });
        return parent::getClientConfig();
    }

    /**
     * Action that renders out the HTML markup for the jstree list of links for documentation pages.
     */
    public function treeview(): DBHTMLText
    {
        $slug = rawurldecode($this->getCurrentDocSlugFromId($this->getRequest()->param('Slug')));
        if ($slug) {
            $this->setCurrentDocSlug($slug);
        }
        return $this->renderWith($this->getTemplatesWithSuffix('_TreeView'));
    }

    /**
     * Action which displays the documentation page for the slug in the remaining URL.
     */
    public function docs(HTTPRequest $request): HTTPResponse
    {
        $this->currentDocSlug = $this->shiftSlugFromRequest($request);
        return $this->getResponseNegotiator()->respond($request);
    }

    /**
     * Action which sends the doc for the slug in the remaining URL as JSON, for the in-context docs panel.
     * The doc has no breadcrumbs, because the panel isn't in the docs navigation tree.
     *
     * @throws HTTPResponse_Exception If the doc doesn't exist or has no content
     */
    public function panel(HTTPRequest $request): HTTPResponse
    {
        // Render the doc without breadcrumbs
        $slug = $this->shiftSlugFromRequest($request);
        $html = $this->renderDoc($slug, false);
        if ($html === null) {
            $this->httpError(404);
        }
        // Send the doc with the other data that the panel shows
        $docData = UserDocsManifest::singleton()->getLocalisedDocData()[$slug];
        $body = json_encode([
            'slug' => $slug,
            'title' => $docData['title'],
            'lang' => i18n::convert_rfc1766($docData['locale']),
            'link' => Director::absoluteURL($this->getDocLink($slug)),
            'html' => $html,
        ], JSON_THROW_ON_ERROR);
        $response = HTTPResponse::create($body);
        $response->addHeader('Content-Type', 'application/json');
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    /**
     * Get the slug from the remaining URL of the request, and tell the request that all of the URL is used.
     * If the request isn't told, the Director assumes there are more actions to do and returns an error response.
     */
    private function shiftSlugFromRequest(HTTPRequest $request): string
    {
        $remaining = $request->remaining();
        $request->shift(substr_count($remaining, '/') + 1);
        // The URL isn't decoded for us, and slugs can contain characters that needed to be encoded.
        return UserDocsManifest::getSlugFromUrlPath($remaining);
    }

    /**
     * Action which sends an image from a documentation root.
     * The "module" and "path" query parameters identify the image. The "v" query parameter changes when the image
     * changes, so that browsers don't use an old copy.
     *
     * @throws HTTPResponse_Exception If the image doesn't exist or can't be shown
     */
    public function image(HTTPRequest $request): HTTPResponse
    {
        $module = $request->getVar('module');
        $path = $request->getVar('path');
        $locator = UserDocsImageLocator::singleton();
        $filePath = null;
        $mimeType = null;
        $rootPath = is_string($module) ? UserDocsManifest::singleton()->getRootPathInModule($module) : null;
        if ($rootPath !== null && is_string($path)) {
            $filePath = $locator->getFilePath($module, $rootPath, $path);
            $mimeType = $filePath ? $locator->getMimeType($filePath) : null;
        }
        $stream = $mimeType ? fopen($filePath, 'rb') : false;
        if (!$stream) {
            $this->httpError(404);
        }
        $response = HTTPStreamResponse::create($stream, filesize($filePath));
        $response->addHeader('Content-Type', $mimeType);
        $response->addHeader('ETag', '"' . $locator->getHash($filePath) . '"');
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        // Stop scripts in SVG images from running if the image is opened directly
        $response->addHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        // The URL changes when the image changes, so browsers can keep the image for a long time
        HTTPCacheControlMiddleware::singleton()->privateCache(true)->setMaxAge(31536000);
        return $response;
    }

    /**
     * Get the current doc as HTML, converted from its markdown file.
     *
     * @throws HTTPResponse_Exception If the current doc doesn't exist or has no content
     */
    public function getRenderedDocs(): DBHTMLText
    {
        $html = $this->currentDocSlug ? $this->renderDoc($this->currentDocSlug) : null;
        if ($html === null) {
            $this->httpError(404);
        }
        return DBField::create_field('HTMLFragment', $html);
    }

    /**
     * Get the doc for the given slug as HTML, converted from its markdown file.
     *
     * @return string|null The HTML, or null if the doc doesn't exist or has no content
     */
    public function renderDoc(string $slug, bool $includeBreadcrumbs = true): ?string
    {
        $docData = UserDocsManifest::singleton()->getLocalisedDocData()[$slug] ?? null;
        if (!$docData || !$docData['hasContent'] || !file_exists($docData['filePath'])) {
            return null;
        }
        $assembler = ExtensionDocAssembler::singleton();
        /** @var MarkdownConverter $converter */
        $converter = Injector::inst()->create(MarkdownConverter::class . '.userdocs');
        $environment = $converter->getEnvironment();
        $environment->addExtension(BaseUrlMarkdownExtension::create(
            $this->Link('docs'),
            $docData,
            $this->Link('image'),
            $assembler->getExtensionData($docData)
        ));
        // Run after the links have the URLs of the docs (priority 0),
        // and before the table of contents copies the headings (priority -150)
        $environment->addEventListener(
            DocumentParsedEvent::class,
            [MissingDocLinkEventHandler::create($this->Link('docs')), 'onDocumentParsed'],
            -100
        );
        if ($includeBreadcrumbs) {
            $environment->addExtension(BreadcrumbsExtension::create($this->getBreadcrumbsForSlug($slug)));
        }
        $environment->addExtension(RelatedDocsExtension::create($docData));
        $assembler->addToEnvironment($environment, $docData);
        $markdown = $assembler->getMarkdown($docData);
        $html = $converter->convert($markdown);
        return $html->getContent();
    }

    /**
     * Get the language of the current doc as a value for the HTML lang attribute.
     * This can be different from the CMS language when a doc has no translation.
     */
    public function getCurrentDocLang(): ?string
    {
        if (!$this->currentDocSlug) {
            return null;
        }
        $docData = UserDocsManifest::singleton()->getLocalisedDocData()[$this->currentDocSlug] ?? null;
        if (!$docData) {
            return null;
        }
        return i18n::convert_rfc1766($docData['locale']);
    }

    public function setCurrentDocSlug(?string $slug): static
    {
        $this->currentDocSlug = $slug;
        return $this;
    }

    public function getCurrentDocSlug(): ?string
    {
        return $this->currentDocSlug;
    }

    /**
     * Get the URL of the doc with the given slug.
     */
    public function getDocLink(string $slug): string
    {
        return Controller::join_links($this->Link('docs'), UserDocsManifest::encodeSlug($slug));
    }

    /**
     * Get a doc slug in a format that is safe to use as an ID in a URL.
     *
     * @param string|null $slug The slug to convert. If null, the current doc slug is used.
     */
    public function getCurrentDocSlugAsId(?string $slug = null): ?string
    {
        if ($slug === null) {
            $slug = $this->currentDocSlug;
        }
        if ($slug === null) {
            return $slug;
        }
        // The slug will be included in the URL using rawurlencode,
        // but some Apache configurations won't allow an encoded
        // slash, so we have to replace it with something else first.
        // Dots are replaced so that the URL isn't read as having a file extension.
        return str_replace(['/', '.'], ['__SLASH__', '__DOT__'], $slug);
    }

    /**
     * Get the URL that loads the navigation tree. The tree opens at the current doc, if there is one.
     */
    public function getTreeViewLink(): string
    {
        $slugId = $this->getCurrentDocSlugAsId();
        if ($slugId === null) {
            return $this->Link('treeview');
        }
        return Controller::join_links($this->Link('treeview'), rawurlencode($slugId));
    }

    /**
     * Returns a Form for record searching for use in templates.
     */
    public function getSearchForm(): SearchForm
    {
        $form = SearchForm::create($this);
        // Allow decorators to modify the form
        $this->extend('updateSearchForm', $form);
        return $form;
    }

    /**
     * Whether the tree has been filtered in this request or not.
     * The tree is only filtered if at least one search field has a value.
     * Empty or whitespace-only values and values that are not strings are ignored, the same as when searching.
     */
    public function treeIsFiltered(): bool
    {
        foreach ($this->getSearchQuery() as $value) {
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }
        return false;
    }

    private function getCurrentDocSlugFromId(?string $id): string
    {
        if ($id === null) {
            return '';
        }
        // Reverse the replacement from getCurrentDocSlugAsId
        return str_replace(['__SLASH__', '__DOT__'], ['/', '.'], $id);
    }

    /**
     * Get the tree (nested unordered list with links to each doc) of documentation pages
     * for the current locale as HTML.
     */
    public function getTreeFor(): DBHTMLText|string
    {
        $treeData = UserDocsManifest::singleton()->getLocalisedTreeData();
        $isFirstPageAssigned = false;
        $renderedTrees = [];
        foreach ($treeData as $root) {
            $renderedTrees[] = $this->renderWith(
                [static::class . '_SubTree'],
                [
                    'controller' => $this,
                    'node' => $this->getNodeData($root, true, $isFirstPageAssigned),
                    'children' => $this->getRenderableChildren($root, $isFirstPageAssigned),
                ],
            );
        }
        return DBField::create_field('HTMLFragment', implode($renderedTrees));
    }

    /**
     * Get the jstree marking classes for this node.
     * Derived from SilverStripe\ORM\Hierarchy\MarkedSet::markingClasses()
     */
    private function getMarkingClasses(array $node): string
    {
        $classes = [];
        // Set jstree open state, or mark it as a leaf (closed) if there are no children
        if (empty($node['children'])) {
            // No children
            $classes[] = "jstree-leaf closed";
        } elseif (str_starts_with($this->currentDocSlug ?? '', $node['slug'] . '/')) {
            // Open with children
            $classes[] = "jstree-open";
        } else {
            // Closed with children
            $classes[] = "jstree-closed closed";
        }
        return implode(' ', $classes);
    }

    private function getRenderableChildren(array $node, bool &$isFirstPageAssigned): ?array
    {
        if (empty($node['children'])) {
            return null;
        }
        $renderable = [];
        foreach ($node['children'] as $childData) {
            $renderable[] = [
                'node' => $this->getNodeData($childData, false, $isFirstPageAssigned),
                'children' => $this->getRenderableChildren($childData, $isFirstPageAssigned),
            ];
        }
        return $renderable;
    }

    private function getNodeData(array $node, bool $isRoot, bool &$isFirstPageAssigned): array
    {
        $isFirstPage = false;
        if (!$isFirstPageAssigned && $node['hasContent']) {
            $isFirstPageAssigned = true;
            $isFirstPage = true;
        }
        return [
            ...$node,
            'isRoot' => $isRoot,
            'isCurrentPage' => $node['slug'] === $this->currentDocSlug,
            'isFirstPage' => $isFirstPage,
            'markingClasses' => $this->getMarkingClasses($node),
        ];
    }

    /**
     * Return the entire tree as a nested set of ULs
     */
    public function treeAsUL(): DBHTMLText|string
    {
        $html = $this->getTreeFor();
        $this->extend('updateTreeAsUL', $html);
        return $html;
    }

    /**
     * Get the HTML markup of results for the current search terms
     */
    public function getSearchResults(): DBHTMLText|string
    {
        if (!$this->treeIsFiltered()) {
            throw new BadMethodCallException('There was no search performed');
        }
        $query = $this->getSearchQuery();
        if (!$this->searchIsSupported()) {
            $this->httpError(400, 'Searching documentation is not supported on this server');
        }
        // The index can be missing after a flush if the page loads with a search query
        $index = SearchIndex::singleton();
        if (!$index->isBuilt()) {
            $index->init();
        }
        $results = PaginatedList::create(
            ArrayList::create($index->search($query)),
            $this->getRequest()
        );
        $results->setPageLength(static::config()->get('search_results_per_page'));
        return $this->renderWith(
            [static::class . '_SearchResults'],
            ['Results' => $results],
        );
    }

    public function getSearchResultSummary(string $slug): DBHTMLText|string
    {
        $query = $this->getSearchQuery(SearchForm::DEFAULT_SEARCH_FIELD);
        if (!is_string($query)) {
            $query = '';
        }
        return DBField::create_field(
            'HTMLFragment',
            SearchIndex::singleton()->createSummary($query, $slug)
        );
    }

    public function initIndex(HTTPRequest $request): HTTPResponse
    {
        if (!$this->searchIsSupported()) {
            $this->jsonError(400, 'Searching documentation is not supported on this server');
        }
        SearchIndex::singleton()->init();
        return $this->jsonSuccess(200, []);
    }

    #[Override]
    public function Breadcrumbs($unlinked = false)
    {
        $crumbs = parent::Breadcrumbs($unlinked);
        if ($this->treeIsFiltered()) {
            $crumbs->add(
                ArrayData::create([
                    'Title' => _t(__CLASS__ . '.BreadcrumbSearchResults', 'Search results'),
                    'Link' => false,
                ])
            );
        }
        return $crumbs;
    }

    /**
     * Get the title and link of each ancestor of the doc with the given slug, starting at the root.
     * See UserDocsManifest::getBreadcrumbs().
     */
    public function getBreadcrumbsForSlug(string $slug): array
    {
        return UserDocsManifest::singleton()->getBreadcrumbs($slug, $this->Link('docs'));
    }

    /**
     * Get the search query from the request, or the value of one field in it.
     * If the query is not an array, for example "?q=value", it is treated as an empty array.
     *
     * @param string|null $key The field to get the value of. If null, the whole query is returned.
     * @return string|array The whole query as an array, or the value of the field.
     * A string value is trimmed. The value can be an array, for example from "?q[key][]=value",
     * or empty string if the field is not set.
     */
    public function getSearchQuery(?string $key = null): string|array
    {
        $query = $this->getRequest()->getVar('q');
        $query = is_array($query) ? $query : [];
        if ($key !== null) {
            $value = $query[$key] ?? '';
            if (is_string($value)) {
                $value = trim($value);
            }
            return $value;
        }
        return $query;
    }

    /**
     * Get an HTML link that searches for a suggested search term for the current search terms.
     * Returns null if there are no search terms, they are not a string, or there is no suggestion.
     * Also returns null if the search is filtered by title, because the suggestion doesn't check
     * if it would match any pages with that title.
     */
    public function getSearchQueryRecommendationLink(): ?string
    {
        $terms = $this->getSearchQuery(SearchForm::DEFAULT_SEARCH_FIELD);
        if (!is_string($terms) || $terms === '') {
            return null;
        }
        $title = $this->getSearchQuery('title');
        if (is_string($title) && $title !== '') {
            return null;
        }
        $suggestion = SearchIndex::singleton()->getQueryRecommendation($terms);
        if ($suggestion === null || $suggestion === '') {
            return null;
        }
        $query = http_build_query(['q' => [SearchForm::DEFAULT_SEARCH_FIELD => $suggestion]]);
        $url = Controller::join_links($this->Link(), '?' . $query);
        return '<a href="'
            . Convert::raw2att($url)
            . '" class="search-results__suggestion">'
            . Convert::raw2xml($suggestion)
            . '</a>';
    }

    public function searchIsSupported(): bool
    {
        $index = SearchIndex::singleton();
        return $index->isSupported();
    }
}
