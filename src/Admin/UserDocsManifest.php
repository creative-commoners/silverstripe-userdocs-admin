<?php

namespace SilverStripe\UserDocs\Admin;

use Collator;
use InvalidArgumentException;
use Normalizer;
use Psr\SimpleCache\CacheInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Manifest\ManifestFileFinder;
use League\CommonMark\Extension\FrontMatter\Data\SymfonyYamlFrontMatterParser;
use League\CommonMark\Extension\FrontMatter\FrontMatterExtension;
use Locale;
use LogicException;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Flushable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Manifest\Module;
use SilverStripe\Core\Manifest\ModuleLoader;
use SilverStripe\Core\Manifest\ModuleResourceLoader;
use SilverStripe\Core\Path;
use SilverStripe\i18n\i18n;
use SilverStripe\UserDocs\Markdown\LinkFixerEventHandler;
use Symfony\Component\Filesystem\Path as FilesystemPath;

/**
 * A utility class which builds a manifest of where to find all user documentation and caches it.
 *
 * It finds the following information:
 *   - The canonical location of the file for each documentation slug.
 *     If more than one module has a doc with the same slug, the module with the highest priority is used.
 *   - Metadata for each doc, such as its title, sort order and frontmatter.
 *   - Which pages have which localisations.
 *   - The tree structure used to display links to the documentation.
 */
class UserDocsManifest implements Flushable
{
    use Configurable;
    use Injectable;

    protected const CACHE_KEY = 'manifest';

    /**
     * The cache key for the ID of the current version of the manifest.
     * Class maps are cached under this ID, so a class map that was built from an older manifest is never used.
     */
    private const CLASS_MAP_GENERATION_ID_CACHE_KEY = 'classMapGenerationID';

    /**
     * Matches a composer package name, e.g. "silverstripe/admin"
     * Refer to https://getcomposer.org/doc/04-schema.md#name
     */
    private const MODULE_NAME_PATTERN = '#^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$#';

    /**
     * Frontmatter keys that only apply to the file they're in, so they're never filled in from another file.
     * The title has its own fallback, and "extends" decides if a file is a doc or an extension.
     */
    private const UNINHERITED_FRONT_MATTER_KEYS = ['title', 'extends'];

    /**
     * The maximum number of characters in a slug.
     * MysqlEngine stores document IDs in a VARCHAR(255) column.
     */
    private const MAX_SLUG_LENGTH = 255;

    /**
     * Paths to directories that contain user documentation.
     *
     * The key is the path and the value is a boolean which sets if the path is included.
     * Each path can be in "module:path" format, or relative to the project root.
     */
    private static array $documentation_roots = [];

    /**
     * Array of properties to cache
     */
    protected array $cachedProperties = [
        'docData',
    ];

    private ?CacheInterface $cache = null;

    /**
     * Whether the manifest data has been built or read from the cache.
     */
    private bool $hasManifestData = false;

    /**
     * The ID of the version of the manifest data that this object has, or null if it doesn't know it.
     * See getLocalisedClassMap().
     */
    private ?string $manifestGenerationID = null;

    /**
     * The full set of doc paths.
     * First key is the module name (e.g. "silverstripe/cms"), from the highest to the lowest priority module
     * Second key is the locale (e.g. "en")
     * Third key is the URL slug (e.g. "some-feature/sub-page")
     * Value is an array with metadata about the file including the full path
     */
    private array $docData = [];

    /**
     * Doc data for the current request, keyed by the list of locales it was resolved for.
     */
    private array $localisedDocData = [];

    /**
     * Doc data for each locale with no locale fallbacks, keyed by locale then slug.
     * See getDocData().
     */
    private ?array $docDataByLocale = null;

    /**
     * Slugs of the docs for each class, keyed by the list of locales it was resolved for.
     * See getLocalisedClassMap().
     */
    private array $localisedClassMap = [];

    /**
     * Collators used to sort docs, keyed by locale and whether they compare numbers by value.
     *
     * @var Collator[]
     */
    private array $collators = [];

    public static function flush(): void
    {
        Injector::inst()->get(CacheInterface::class . '.userdocsmanifest')->clear();
    }

    /**
     * Get the request locale and fallbacks in order of precedence.
     *
     * @return string[]
     */
    public static function getLocalePriority(): array
    {
        $userLocale = i18n::get_locale();
        $fallbackUserLocale = Locale::getPrimaryLanguage($userLocale);
        $defaultLocale = i18n::config()->uninherited('default_locale');
        $fallbackDefaultLocale = Locale::getPrimaryLanguage($defaultLocale);
        // We make it unique to avoid duplicate data in the merge.
        return array_unique([
            $userLocale,
            $fallbackUserLocale,
            $defaultLocale,
            $fallbackDefaultLocale,
            'en',
        ]);
    }

    /**
     * Initialise the documentation manifest
     */
    public function init(bool $includeTests = false): void
    {
        $this->cache = $this->buildCache();
        // If cache is safe to use, use it
        if (
            $this->cache
            && ($data = $this->cache->get(static::CACHE_KEY))
            && $this->setManifestData($data)
        ) {
            return;
        }
        // Otherwise build from scratch
        $this->regenerate($this->getDocRoots(), $includeTests);
    }

    /**
     * Completely regenerates the manifest file.
     *
     * @param string[] $validPaths Absolute paths to directories that contain user documentation
     */
    public function regenerate(array $validPaths, bool $includeTests): void
    {
        // Reset the manifest so stale info doesn't cause errors.
        $this->setManifestData([]);
        // Get metadata about all user documentation
        $docData = [];
        $finder = new ManifestFileFinder();
        $finder->setOptions([
            'name_regex' => '/.*\\.md$/',
            'ignore_tests' => !$includeTests,
            'file_callback' => function ($fileName, $filePath) use ($validPaths, &$docData) {
                $basePath = $this->findBasePath($filePath, $validPaths);
                if ($basePath) {
                    $this->handleFile($docData, $fileName, $filePath, $basePath);
                }
            },
        ]);
        $finder->find(BASE_PATH);
        $docData = $this->resolveExtensionKeys($docData);
        $this->warnAboutDocsWithoutContent($docData);
        $this->warnAboutAddedRelatedDocs($docData);
        $data = [
            'docData' => $this->sortModulesByPriority($docData),
            'generationID' => bin2hex(random_bytes(8)),
        ];
        $this->setManifestData($data);
        if ($this->cache) {
            $this->cache->set(static::CACHE_KEY, $data);
        }
        // Use a new ID for class maps, so that class maps built from the old manifest are never used.
        // Clearing the cache isn't enough: regenerate() can run without a flush, and a request that read
        // the old manifest before this can still cache a class map after this.
        $this->buildCache()?->set(UserDocsManifest::CLASS_MAP_GENERATION_ID_CACHE_KEY, $data['generationID']);
    }

    /**
     * Sort the doc data for each module so the module with the highest priority comes first,
     * as determined by the module manifest.
     */
    private function sortModulesByPriority(array $data): array
    {
        // Use array_values() so array_search() returns positions, not the module name keys.
        $sortedModules = array_values(array_map(
            fn (Module $module) => $module->getName(),
            ModuleLoader::inst()->getManifest()->getModules()
        ));
        uksort($data, function (string $moduleA, string $moduleB) use ($sortedModules) {
            $posA = array_search($moduleA, $sortedModules);
            $posB = array_search($moduleB, $sortedModules);

            // If a module isn't in the module manifest, treat it as the least important module.
            // That *shouldn't* ever happen but it doesn't hurt to account for the edge case.
            if ($posA === false) {
                return 1;
            }
            if ($posB === false) {
                return -1;
            }
            return $posA <=> $posB;
        });
        return $data;
    }

    /**
     * Remove extensions of modules that aren't installed, and store the position of the module
     * each remaining extension belongs to. A removed extension of a root is replaced with a placeholder.
     */
    private function resolveExtensionKeys(array $data): array
    {
        $modulePositions = array_flip(array_keys(ModuleLoader::inst()->getManifest()->getModules()));
        foreach ($data as $module => $moduleData) {
            foreach ($moduleData as $locale => $localeData) {
                foreach ($localeData as $slug => $docDatum) {
                    if (!$docDatum['isExtension']) {
                        continue;
                    }
                    $key = $docDatum['extensionKey'];
                    if (isset($modulePositions[$key])) {
                        $data[$module][$locale][$slug]['extensionPosition'] = $modulePositions[$key];
                        continue;
                    }
                    // An extension of a module that isn't installed is silently ignored,
                    // but a key that isn't a module name is probably a mistake.
                    if (!preg_match(UserDocsManifest::MODULE_NAME_PATTERN, $key)) {
                        Injector::inst()->get(LoggerInterface::class)->warning(
                            "Documentation at {$docDatum['filePath']} has \"extends: $key\", which isn't"
                            . ' a module name'
                        );
                    }
                    if (str_contains($slug, '/')) {
                        unset($data[$module][$locale][$slug]);
                        continue;
                    }
                    // Other docs in this root need the root, so replace the root's index.md with a placeholder
                    $data[$module][$locale][$slug] = $this->createRootPlaceholder($docDatum);
                }
            }
        }
        return $data;
    }

    /**
     * Get placeholder data for a root folder, from the data for the index.md file of that root.
     */
    private function createRootPlaceholder(array $indexDocDatum): array
    {
        $rootDir = dirname($indexDocDatum['filePath']);
        return [
            ...$indexDocDatum,
            'frontMatter' => [],
            'title' => $this->fileNameToTitle(basename($rootDir), $rootDir),
            'isExtension' => false,
            'extensionKey' => null,
            'isIndex' => false,
            'hasContent' => false,
            'fileName' => basename($rootDir),
            'filePath' => $rootDir,
            'pathFromLocale' => dirname($indexDocDatum['pathFromLocale']),
        ];
    }

    /**
     * Only root nodes are allowed to lack content, so log a warning for any other doc without content.
     * Extensions without content are allowed, because they can remove another extension or only change a title.
     */
    private function warnAboutDocsWithoutContent(array $data): void
    {
        foreach ($data as $moduleData) {
            foreach ($moduleData as $localeData) {
                foreach ($localeData as $docDatum) {
                    if (
                        !$docDatum['hasContent']
                        && !$docDatum['isExtension']
                        && str_contains($docDatum['slug'], '/')
                    ) {
                        Injector::inst()->get(LoggerInterface::class)->warning(
                            'Documentation at ' . $docDatum['filePath'] . ' has no content'
                        );
                    }
                }
            }
        }
    }

    /**
     * Log a warning for each invalid entry, and each entry with an anchor, in the "add_related_docs" key
     * of any doc or extension. A valid entry for a doc that doesn't exist gets no warning,
     * because the doc can be in an optional module.
     */
    private function warnAboutAddedRelatedDocs(array $data): void
    {
        foreach ($data as $moduleData) {
            foreach ($moduleData as $localeData) {
                foreach ($localeData as $docDatum) {
                    $this->resolveAddedRelatedDocs($docDatum, true);
                }
            }
        }
    }

    /**
     * Sort doc data into the order it's shown in the tree.
     *
     * @param string $locale The locale whose rules are used to compare text
     */
    private function sortDocData(array $docData, string $locale): array
    {
        // Check the type of each title once, instead of once for each comparison
        $sortTitles = [];
        foreach ($docData as $docDatum) {
            $title = $docDatum['title'];
            $sortTitles[$docDatum['slug']] = [
                'title' => $title,
                'isNumeric' => $this->isNumericTitle($title),
                'isVersion' => $this->isVersionTitle($title),
            ];
        }
        uasort($docData, fn (array $a, array $b) => $this->compareDocData($a, $b, $locale, $sortTitles));
        return $docData;
    }

    /**
     * Compare two docs for uasort(), so they're in the order they appear in the navigation tree.
     * Roots come first, then docs are grouped by parent. See compareSiblings() for the order in each group.
     *
     * @param array $sortTitles The sort title of each doc and whether it's a number or version, keyed by slug
     */
    private function compareDocData(array $a, array $b, string $locale, array $sortTitles): int
    {
        $isRootA = $a['parentSlug'] === null;
        $isRootB = $b['parentSlug'] === null;
        if ($isRootA !== $isRootB) {
            return $isRootA ? -1 : 1;
        }
        if ($a['parentSlug'] !== $b['parentSlug']) {
            return strcmp($a['parentSlug'], $b['parentSlug']);
        }
        return $this->compareSiblings($a, $b, $locale, $sortTitles);
    }

    /**
     * Compare two docs that have the same parent.
     * This follows the rules of the navigation on docs.silverstripe.org, but compares the localised titles
     * using the rules of the given locale, so localised docs are in the order of their own language.
     */
    private function compareSiblings(array $a, array $b, string $locale, array $sortTitles): int
    {
        $isFolderA = $this->isFolder($a);
        $isFolderB = $this->isFolder($b);
        if ($a['order'] !== null && $b['order'] !== null) {
            if ($a['order'] !== $b['order']) {
                return $a['order'] <=> $b['order'];
            }
            if ($isFolderA !== $isFolderB) {
                return $isFolderA ? -1 : 1;
            }
            return $this->compareTitles($a, $b, $locale, $sortTitles);
        }
        // Check the prefix before the type, so the order is the same for any input order
        if ($a['order'] !== null) {
            return -1;
        }
        if ($b['order'] !== null) {
            return 1;
        }
        if ($isFolderA !== $isFolderB) {
            return $isFolderA ? 1 : -1;
        }
        return $this->compareTitles($a, $b, $locale, $sortTitles);
    }

    /**
     * Compare the titles of two docs. Numbers and version numbers are compared by value.
     * Docs with titles that are equal to the collator are compared by path, so the order is always the same.
     */
    private function compareTitles(array $a, array $b, string $locale, array $sortTitles): int
    {
        $titleA = $sortTitles[$a['slug']];
        $titleB = $sortTitles[$b['slug']];
        $isNumeric = ($titleA['isNumeric'] && $titleB['isNumeric']) || ($titleA['isVersion'] && $titleB['isVersion']);
        return $this->getCollator($locale, $isNumeric)->compare($titleA['title'], $titleB['title'])
            ?: strcmp($a['pathFromLocale'], $b['pathFromLocale']);
    }

    /**
     * Check if the doc is a folder, either with an index.md file or as a root without one.
     */
    private function isFolder(array $docDatum): bool
    {
        return $docDatum['isIndex'] || $this->isRootWithoutIndex($docDatum);
    }

    /**
     * Check if the title is a number in the formats that JavaScript's Number() accepts.
     */
    private function isNumericTitle(string $title): bool
    {
        $title = trim($title);
        return $title === ''
            || is_numeric($title)
            || preg_match('/^([+-]?Infinity|0[xX][0-9a-fA-F]+|0[bB][01]+|0[oO][0-7]+)\z/', $title);
    }

    /**
     * Check if the title is a semantic version number, such as "1.2.3" or "1.2.3-beta1".
     */
    private function isVersionTitle(string $title): bool
    {
        return (bool) preg_match('/^\d+\.\d+\.\d+(-(alpha|beta|rc)\d*)?\z/', $title);
    }

    /**
     * Get a collator that compares strings the same way as JavaScript's
     * localeCompare() with "case" sensitivity, using the rules of the given locale.
     */
    private function getCollator(string $locale, bool $isNumeric): Collator
    {
        $key = $locale . ($isNumeric ? '|numeric' : '');
        if (!isset($this->collators[$key])) {
            $collator = new Collator($locale);
            $collator->setStrength(Collator::PRIMARY);
            $collator->setAttribute(Collator::CASE_LEVEL, Collator::ON);
            $collator->setAttribute(Collator::NUMERIC_COLLATION, $isNumeric ? Collator::ON : Collator::OFF);
            $this->collators[$key] = $collator;
        }
        return $this->collators[$key];
    }

    private function findBasePath(string $filePath, array $validPaths): string|false
    {
        foreach ($validPaths as $candidate) {
            if (FilesystemPath::isBasePath($candidate, $filePath)) {
                return $candidate;
            }
        }
        return false;
    }

    /**
     * Visit a file to inspect for user help documentation.
     * Updates the $data array in place, so that further transformations (e.g. sorting) can be done
     * before storing the data as manifest state.
     *
     * @param array $data The array the file's metadata will be added to
     * @param string $basePath The path to the registered documentation folder this file comes from
     */
    public function handleFile(array &$data, string $fileName, string $filePath, string $basePath): void
    {
        [$frontMatter, $hasContent] = $this->readFrontMatter($filePath);
        $isIndex = $fileName === 'index.md';
        $moduleObj = ModuleLoader::inst()->getManifest()->getModuleByPath($filePath);
        $module = $moduleObj->getName();
        $extensionKey = $this->getExtensionKey($frontMatter['extends'] ?? false, $module);

        $pathFromBase = ltrim(FilesystemPath::makeRelative($filePath, $basePath), '/');
        $locale = explode('/', $pathFromBase)[0];
        $pathFromLocale = ltrim(FilesystemPath::makeRelative($pathFromBase, $locale), '/');
        $isRootDir = is_dir($filePath) && !str_contains($pathFromLocale, '/');
        if (!$isRootDir) {
            $this->validateHasRootDir($pathFromLocale);
        }
        $slug = $this->getSlugForPath($pathFromLocale, $isRootDir);
        $invalidSlugReason = $this->getInvalidSlugReason($slug);
        if ($invalidSlugReason !== null) {
            Injector::inst()->get(LoggerInterface::class)->warning(
                "Documentation at $filePath is skipped, because $invalidSlugReason"
            );
            return;
        }
        $parentSlug = dirname($slug);
        if ($parentSlug === '.') {
            $parentSlug = null;
        }

        if (!array_key_exists($locale, $data[$module] ?? [])) {
            $data[$module][$locale] = [];
        }

        // Make sure root node data is registered if it has no doc file.
        // Note we don't register branch nodes in the same way because those should always have associated docs.
        if (
            $parentSlug !== null
            && !array_key_exists($parentSlug, $data[$module][$locale])
            && !str_contains($parentSlug, '/')
        ) {
            $basePathWithLocale = Path::join($basePath, $locale);
            $rootDirName = explode('/', $pathFromLocale)[0];
            $this->handleFile($data, $rootDirName, Path::join($basePathWithLocale, $rootDirName), $basePath);
        }

        $title = trim($frontMatter['title'] ?? '');
        $data[$module][$locale][$slug] = [
            'order' => $this->extractOrderFromFilename($isIndex ? basename(dirname($filePath)) : $fileName),
            'frontMatter' => $frontMatter,
            'title' => $title !== '' ? $title : $this->fileNameToTitle($fileName, $filePath),
            'isExtension' => $extensionKey !== null,
            'extensionKey' => $extensionKey,
            'isIndex' => $isIndex,
            'hasContent' => $hasContent,
            'fileName' => $fileName,
            'filePath' => $filePath,
            'module' => $module,
            'locale' => $locale,
            'slug' => $slug,
            'parentSlug' => $parentSlug,
            // Used to find resources such as images, which are relative to the file
            'rootPathInModule' => ltrim(FilesystemPath::makeRelative($basePath, $moduleObj->getPath()), '/'),
            'pathFromLocale' => $pathFromLocale,
        ];
    }

    /**
     * Get the reason why the slug can't be used, or null if it can be used.
     * The search index uses slugs as document IDs. Search engines change numeric IDs to integers,
     * RedisEngine uses ":" to separate the parts of its keys, and MysqlEngine limits the length of IDs.
     * Only a root slug can be numeric, so a numeric root makes all slugs in that root invalid.
     */
    private function getInvalidSlugReason(string $slug): ?string
    {
        if (str_contains($slug, ':')) {
            return 'its path contains ":"';
        }
        if (mb_strlen($slug) > UserDocsManifest::MAX_SLUG_LENGTH) {
            return sprintf(
                'its path is longer than %d characters without numeric prefixes and the file extension',
                UserDocsManifest::MAX_SLUG_LENGTH
            );
        }
        if (is_numeric(explode('/', $slug)[0])) {
            return 'the name of its root folder is a number';
        }
        return null;
    }

    /**
     * Parse only the front matter of the file. Directories have no front matter and no content.
     *
     * @return array The front matter, then whether the file has content after the front matter
     */
    private function readFrontMatter(string $filePath): array
    {
        if (is_dir($filePath)) {
            return [[], false];
        }
        // Use the same YAML parser on all hosts, so values such as "yes" are read the same way
        $frontMatterExtension = Injector::inst()->create(
            FrontMatterExtension::class,
            Injector::inst()->create(SymfonyYamlFrontMatterParser::class)
        );
        $result = $frontMatterExtension->getFrontMatterParser()->parse(file_get_contents($filePath));
        return [$result->getFrontMatter(), !empty(trim($result->getContent()))];
    }

    /**
     * Check that there's at least one directory between the locale and the file.
     */
    private function validateHasRootDir(string $pathFromLocale): void
    {
        $dir = dirname($pathFromLocale);
        if ($dir === '.' || $dir === '/' || $dir === '\\') {
            throw new InvalidArgumentException(
                'User documentation files must have at least one directory between the locale and file.'
            );
        }
    }

    /**
     * Get the path to the documentation root in the given module.
     *
     * @return string|null The path relative to the module root, or null if the module has no docs
     */
    public function getRootPathInModule(string $module): ?string
    {
        // All docs in a module have the same root, so use the first one
        foreach ($this->docData[$module] ?? [] as $localeData) {
            foreach ($localeData as $docDatum) {
                return $docDatum['rootPathInModule'];
            }
        }
        return null;
    }

    /**
     * Get the metadata about documentation, optionally for a single locale.
     * For each locale, the doc from the module with the highest priority that has the doc in that locale is used.
     * Note that this does not include the locale fallbacks - use getLocalisedDocData()
     * if you need the data to be flowing through the locale cascade.
     * Extensions are added to each doc in the same way as getLocalisedDocData().
     *
     * @return array Doc data keyed by slug if a locale is given, otherwise keyed by locale then slug
     */
    public function getDocData(?string $locale = null): array
    {
        if ($this->docDataByLocale === null) {
            $pages = [];
            $extensions = [];
            foreach ($this->docData as $moduleData) {
                foreach ($moduleData as $moduleLocale => $localeData) {
                    foreach ($localeData as $slug => $docDatum) {
                        if ($docDatum['isExtension']) {
                            $extensions[$moduleLocale][$slug][$docDatum['extensionKey']] ??= $docDatum;
                            continue;
                        }
                        // A doc from a higher priority module wins,
                        // unless it's only a placeholder for a root folder without an index.md file
                        $existing = $pages[$moduleLocale][$slug] ?? null;
                        if (
                            !$existing
                            || ($this->isRootWithoutIndex($existing) && !$this->isRootWithoutIndex($docDatum))
                        ) {
                            $pages[$moduleLocale][$slug] = $docDatum;
                        }
                    }
                }
            }
            $this->docDataByLocale = [];
            foreach (array_keys($pages + $extensions) as $moduleLocale) {
                $localePages = $pages[$moduleLocale] ?? [];
                $localeExtensions = $extensions[$moduleLocale] ?? [];
                $parentSlugs = $this->getParentSlugs($localePages);
                foreach (array_keys($localePages + $localeExtensions) as $slug) {
                    $docDatum = $this->addExtensions(
                        $localePages[$slug] ?? null,
                        $localeExtensions[$slug] ?? [],
                        [$moduleLocale],
                        isset($parentSlugs[$slug])
                    );
                    if ($docDatum !== null) {
                        $this->docDataByLocale[$moduleLocale][$slug] = $docDatum;
                    }
                }
            }
        }
        if ($locale !== null) {
            return $this->docDataByLocale[$locale] ?? [];
        }
        return $this->docDataByLocale;
    }

    /**
     * Get all data about documentation for the current locale.
     *
     * For each doc, the module with the highest priority that has the doc in any of the current locales is used.
     * Within that module, the current locale falls back to the shortened locale and then to the default locale.
     * For example pt_BR will fallback to pt which will then fallback to en_US which falls back to en.
     *
     * Extensions are kept separately for each doc, keyed by their extension key. Each extension key uses the same
     * rules as docs, and falls back separately from the doc it extends.
     *
     * Frontmatter keys that a doc doesn't have are filled in from the docs it overrides or translates,
     * except for keys in UNINHERITED_FRONT_MATTER_KEYS. See inheritFrontMatter().
     */
    public function getLocalisedDocData(): array
    {
        $locales = static::getLocalePriority();
        $key = implode(',', $locales);
        if (isset($this->localisedDocData[$key])) {
            return $this->localisedDocData[$key];
        }
        [$pageFiles, $extensionFiles] = $this->getDocFiles($locales);
        $pages = [];
        foreach ($pageFiles as $slug => $files) {
            $pages[$slug] = $this->chooseDoc($files, $locales);
        }
        $extensions = [];
        foreach ($extensionFiles as $slug => $filesByKey) {
            foreach ($filesByKey as $extensionKey => $files) {
                $extensions[$slug][$extensionKey] = $this->chooseDoc($files, $locales);
            }
        }
        $result = [];
        $parentSlugs = $this->getParentSlugs($pages);
        foreach (array_keys($pages + $extensions) as $slug) {
            $docDatum = $this->addExtensions(
                $pages[$slug] ?? null,
                $extensions[$slug] ?? [],
                $locales,
                isset($parentSlugs[$slug])
            );
            if ($docDatum !== null) {
                $result[$slug] = $docDatum;
            }
        }
        $this->localisedDocData[$key] = $this->sortDocData($result, $locales[0]);
        return $this->localisedDocData[$key];
    }

    /**
     * Get the title and link of each ancestor of the doc with the given slug, starting at the root.
     * The link is null for ancestors without content.
     *
     * @param string $baseUrl The URL that doc slugs are relative to
     * @throws InvalidArgumentException if the slug is not in the localised data
     */
    public function getBreadcrumbs(string $slug, string $baseUrl): array
    {
        $docData = $this->getLocalisedDocData();
        if (!array_key_exists($slug, $docData)) {
            throw new InvalidArgumentException('Slug must be in the localised data');
        }
        $breadcrumbs = [];
        $parentSlug = $docData[$slug]['parentSlug'];
        while ($parentSlug !== null && isset($docData[$parentSlug])) {
            $parent = $docData[$parentSlug];
            $href = null;
            if ($parent['hasContent']) {
                $href = Controller::join_links($baseUrl, static::encodeSlug($parent['slug']));
            }
            array_unshift($breadcrumbs, [
                'title' => $parent['title'],
                'href' => $href,
            ]);
            $parentSlug = $parent['parentSlug'];
        }
        return $breadcrumbs;
    }

    /**
     * Get the hierarchical-structured tree data for the current locale.
     * Uses the same docs as getLocalisedDocData().
     */
    public function getLocalisedTreeData(): array
    {
        return $this->collateTreeData($this->getLocalisedDocData());
    }

    /**
     * Get the slugs of the docs that name each class in their frontmatter, for the current locale.
     * Only docs with content are included.
     *
     * Each class map is cached, so the manifest is only read when the class map for the locale isn't in the cache.
     *
     * Docs that have the class in "primary_for" come first, and then docs are in the order of the navigation tree.
     * The first doc for a class is its main doc.
     *
     * @return array Lists of slugs keyed by lowercase class name
     */
    public function getLocalisedClassMap(): array
    {
        $key = implode(',', static::getLocalePriority());
        if (isset($this->localisedClassMap[$key])) {
            return $this->localisedClassMap[$key];
        }
        // Get the class map from the cache
        $cache = $this->buildCache();
        $generationID = $cache ? $this->getClassMapGenerationID($cache) : null;
        $classMap = null;
        if ($cache && $generationID !== null) {
            $classMap = $cache->get($this->getClassMapCacheKey($generationID, $key));
        }
        // Build the class map from the manifest if it isn't in the cache, and cache it
        if (!is_array($classMap)) {
            $classMap = $this->buildLocalisedClassMap();
            // Use the generation ID of the manifest that the class map was built from,
            // in case the manifest was regenerated since the generation ID was read
            $generationID = $this->manifestGenerationID ?? $generationID;
            if ($cache && $generationID !== null) {
                $cache->set($this->getClassMapCacheKey($generationID, $key), $classMap);
            }
        }
        $this->localisedClassMap[$key] = $classMap;
        return $classMap;
    }

    private function getClassMapCacheKey(string $generationID, string $localesKey): string
    {
        return 'classMap_' . $generationID . '_' . md5($localesKey);
    }

    /**
     * Build the class map for the current locale from the manifest. See getLocalisedClassMap().
     */
    private function buildLocalisedClassMap(): array
    {
        if (!$this->hasManifestData) {
            $this->init();
        }
        // Get the slugs of the docs for each class, separating the docs that are primary for the class
        $docData = $this->getLocalisedDocData();
        $primarySlugs = [];
        $otherSlugs = [];
        foreach ($this->getSlugsInTreeOrder($docData) as $slug) {
            $docDatum = $docData[$slug];
            if (!$docDatum['hasContent']) {
                continue;
            }
            $primaryFor = $this->normaliseClassNames($docDatum['frontMatter']['primary_for'] ?? []);
            foreach (array_keys($this->getDocClasses($docDatum)) as $class) {
                if (isset($primaryFor[$class])) {
                    $primarySlugs[$class][] = $slug;
                } else {
                    $otherSlugs[$class][] = $slug;
                }
            }
        }
        // Put the slugs of the primary docs first
        $classMap = [];
        foreach (array_keys($primarySlugs + $otherSlugs) as $class) {
            $classMap[$class] = [...($primarySlugs[$class] ?? []), ...($otherSlugs[$class] ?? [])];
        }
        return $classMap;
    }

    /**
     * Get the ID of the version of the manifest that class maps are cached under.
     *
     * If this object already has manifest data, the ID of that data is used, so that a class map built from an older
     * manifest is never cached under the ID of a newer one. Otherwise the ID of the current manifest comes from the
     * cache. If the cache doesn't have it, the manifest is read to find it.
     *
     * @return string|null The ID, or null if the manifest data has no ID, in which case class maps aren't cached
     */
    private function getClassMapGenerationID(CacheInterface $cache): ?string
    {
        // Use the ID of the manifest data that this object has
        if ($this->manifestGenerationID !== null) {
            return $this->manifestGenerationID;
        }
        // Use the ID of the current manifest from the cache
        $generationID = $cache->get(UserDocsManifest::CLASS_MAP_GENERATION_ID_CACHE_KEY);
        if (is_string($generationID) && $generationID !== '') {
            return $generationID;
        }
        // Read the manifest to find its ID, and put the ID back in the cache
        if (!$this->hasManifestData) {
            $this->init();
        }
        if ($this->manifestGenerationID !== null) {
            $cache->set(UserDocsManifest::CLASS_MAP_GENERATION_ID_CACHE_KEY, $this->manifestGenerationID);
        }
        return $this->manifestGenerationID;
    }

    /**
     * Get the classes that a doc names in the "classes" key of its frontmatter,
     * including classes that its extensions add.
     * Names that aren't the name of a class are left out, because docs can be for classes from modules
     * that aren't installed.
     *
     * @param array $docDatum Doc data from getLocalisedDocData() or getDocData()
     * @return string[] Class names keyed by lowercase class name
     */
    public function getDocClasses(array $docDatum): array
    {
        $classes = $this->normaliseClassNames($docDatum['frontMatter']['classes'] ?? []);
        foreach ($docDatum['extensions'] ?? [] as $extension) {
            $classes += $this->normaliseClassNames($extension['frontMatter']['classes'] ?? []);
        }
        return $classes;
    }

    /**
     * Get the slugs of the docs named in the "add_related_docs" key of a doc.
     * The slugs named by the extensions of the doc come after them.
     * Invalid entries are left out. A warning for them is logged when the manifest is generated.
     * The docs for the slugs might not exist.
     *
     * @param array $docDatum Doc data from getLocalisedDocData() or getDocData()
     * @return string[]
     */
    public function getAddedRelatedDocSlugs(array $docDatum): array
    {
        $slugs = $this->resolveAddedRelatedDocs($docDatum, false);
        foreach ($docDatum['extensions'] ?? [] as $extension) {
            foreach ($this->resolveAddedRelatedDocs($extension, false) as $slug) {
                $slugs[] = $slug;
            }
        }
        return $slugs;
    }

    /**
     * Get the slugs for the "add_related_docs" key in the frontmatter of one doc or extension.
     * Paths are resolved in the same way as links between docs.
     *
     * @param bool $logWarnings Whether to log a warning for each invalid entry and each entry with an anchor
     * @return string[] The slugs of the valid entries
     */
    private function resolveAddedRelatedDocs(array $docDatum, bool $logWarnings): array
    {
        $slugs = [];
        $logger = $logWarnings ? Injector::inst()->get(LoggerInterface::class) : null;
        $warningStart = "Documentation at {$docDatum['filePath']} has";
        $value = $docDatum['frontMatter']['add_related_docs'] ?? [];
        if (is_string($value)) {
            $value = [$value];
        }
        if (!is_array($value)) {
            $logger?->warning("$warningStart an invalid \"add_related_docs\" value."
                . ' It must be a string or a list of strings.');
            return $slugs;
        }
        $dir = $docDatum['isIndex'] ? $docDatum['slug'] : dirname($docDatum['slug']);
        foreach ($value as $entry) {
            if (!is_string($entry)) {
                $logger?->warning("$warningStart an invalid \"add_related_docs\" entry. It is not a string.");
                continue;
            }
            if (
                preg_match(LinkFixerEventHandler::EXTERNAL_URL_PATTERN, $entry)
                || !preg_match(LinkFixerEventHandler::DOC_LINK_PATTERN, $entry, $matches)
            ) {
                $logger?->warning("$warningStart an invalid \"add_related_docs\" entry \"$entry\"."
                    . ' It is not a link to a doc.');
                continue;
            }
            // Same as links between docs: the slug is made from the path in the entry, then joined to the folder
            $slug = $this->getSlugForPath($matches['path']);
            $slug = str_starts_with($slug, '/') ? ltrim($slug, '/') : "$dir/$slug";
            // The "./" prefix stops a leading "~" from being read as the home directory
            $slug = FilesystemPath::canonicalize("./$slug");
            if ($slug === '..' || str_starts_with($slug, '../')) {
                $logger?->warning("$warningStart an invalid \"add_related_docs\" entry \"$entry\"."
                    . ' It is outside the documentation root.');
                continue;
            }
            if (isset($matches['anchor'])) {
                $logger?->warning("$warningStart an \"add_related_docs\" entry \"$entry\" with an anchor."
                    . ' The anchor is ignored.');
            }
            $slugs[] = $slug;
        }
        return $slugs;
    }

    /**
     * Get the URL slug for the given documentation file/folder path.
     * The slug for an index file with no directory, such as "index.md", is ".".
     */
    public function getSlugForPath(string $path, bool $isRootDir = false): string
    {
        if (!$isRootDir) {
            // Strip file extension and validate there's a root
            $dir = dirname($path);
            $file = pathinfo($path, PATHINFO_FILENAME);
            // Check for index first, so "index.md" resolves to its folder ("."), not to an "index" page
            if ($file === 'index') {
                $path = $dir;
            } elseif ($dir === '.') {
                $path = $file;
            } else {
                $path = implode('/', [$dir, $file]);
            }
        }
        // Make lowercase and remove prefix numbering
        $segments = explode('/', $path);
        $parts = array_map(
            fn (string $segment): string => mb_strtolower(preg_replace('/^\d+_/', '', $segment)),
            $segments
        );
        // Join parts into a single slug path.
        $slug = implode('/', $parts);
        // Use the composed (NFC) form, so "é" as one character and as "e" plus an accent give the same slug.
        return Normalizer::normalize($slug, Normalizer::FORM_C) ?: $slug;
    }

    /**
     * Encode each segment of the slug so that it can be used in a URL.
     * Dots are encoded so that the URL isn't read as having a file extension,
     * except in "." and ".." segments.
     */
    public static function encodeSlug(string $slug): string
    {
        $segments = [];
        foreach (explode('/', $slug) as $segment) {
            if ($segment === '.' || $segment === '..') {
                $segments[] = $segment;
            } else {
                $segments[] = str_replace('.', '%2E', rawurlencode($segment));
            }
        }
        return implode('/', $segments);
    }

    /**
     * Get the slug from the path of a doc URL, relative to the URL of the docs action.
     * This removes any query string or anchor, and decodes the path.
     */
    public static function getSlugFromUrlPath(string $path): string
    {
        $slug = rawurldecode(substr($path, 0, strcspn($path, '?#')));
        // Slugs are in the composed (NFC) form, so the URL must be too.
        return Normalizer::normalize($slug, Normalizer::FORM_C) ?: $slug;
    }

    /**
     * A root folder without an index.md file only has placeholder data,
     * so it must not replace data for the same root from another locale or module.
     */
    private function isRootWithoutIndex(array $docDatum): bool
    {
        return !$docDatum['isIndex'] && !str_contains($docDatum['slug'], '/');
    }

    /**
     * Get the class names from a frontmatter value, which can be one class name or a list of them.
     * Names that aren't the name of a class are left out.
     *
     * @return string[] Class names keyed by lowercase class name
     */
    private function normaliseClassNames(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }
        if (!is_array($value)) {
            return [];
        }
        $classes = [];
        foreach ($value as $className) {
            // Check the manifest instead of autoloading, so a name never loads a file
            if (!is_string($className) || !ClassInfo::exists($className)) {
                continue;
            }
            // This also removes a leading backslash and corrects the case
            $className = ClassInfo::class_name($className);
            $classes[strtolower($className)] = $className;
        }
        return $classes;
    }

    /**
     * Get the slugs of the docs in the order they're shown in the navigation tree.
     * Docs that aren't in the tree come last.
     *
     * @param array $docData Doc data keyed by slug, sorted by sortDocData()
     * @return string[]
     */
    private function getSlugsInTreeOrder(array $docData): array
    {
        $roots = [];
        $childrenByParent = [];
        foreach ($docData as $slug => $docDatum) {
            if ($docDatum['parentSlug'] === null) {
                $roots[] = $slug;
            } else {
                $childrenByParent[$docDatum['parentSlug']][] = $slug;
            }
        }
        $slugs = [];
        foreach ($roots as $root) {
            $this->addSlugsInTreeOrder($root, $childrenByParent, $slugs);
        }
        // A doc whose parent has no doc data isn't in the tree
        foreach (array_keys($docData) as $slug) {
            $slugs[$slug] ??= $slug;
        }
        return array_values($slugs);
    }

    /**
     * Add the slug and the slugs of its descendants to the list, in the order they're shown in the navigation tree.
     *
     * @param array $childrenByParent Lists of child slugs keyed by parent slug
     * @param string[] $slugs The list to add to, keyed by slug
     */
    private function addSlugsInTreeOrder(string $slug, array $childrenByParent, array &$slugs): void
    {
        $slugs[$slug] = $slug;
        foreach ($childrenByParent[$slug] ?? [] as $childSlug) {
            $this->addSlugsInTreeOrder($childSlug, $childrenByParent, $slugs);
        }
    }

    /**
     * Get the files in the given locales for each slug, in order of precedence.
     * Files from a higher priority module come first. Files from the same module are in the order of the locales.
     *
     * @param string[] $locales Locales in order of precedence
     * @return array Lists of files keyed by slug, then lists of extension files keyed by slug and extension key
     */
    private function getDocFiles(array $locales): array
    {
        $pageFiles = [];
        $extensionFiles = [];
        foreach ($this->docData as $moduleData) {
            foreach ($locales as $locale) {
                foreach ($moduleData[$locale] ?? [] as $slug => $docDatum) {
                    if ($docDatum['isExtension']) {
                        $extensionFiles[$slug][$docDatum['extensionKey']][] = $docDatum;
                    } else {
                        $pageFiles[$slug][] = $docDatum;
                    }
                }
            }
        }
        return [$pageFiles, $extensionFiles];
    }

    /**
     * Choose which of the files for a slug to use, and fill in the frontmatter it doesn't have from the other files.
     * The first file is used, unless it's only a placeholder for a root folder without an index.md file.
     *
     * @param array $files Files for the same slug in order of precedence, from getDocFiles()
     * @param string[] $locales The locales that were passed to getDocFiles()
     */
    private function chooseDoc(array $files, array $locales): array
    {
        $chosen = null;
        foreach ($files as $file) {
            if (!$chosen || ($this->isRootWithoutIndex($chosen) && !$this->isRootWithoutIndex($file))) {
                $chosen = $file;
            }
        }
        return $this->inheritFrontMatter($chosen, $files, $locales);
    }

    /**
     * Fill in frontmatter keys that the doc doesn't have from the files it replaces, in order of precedence.
     * This lets a translation or an override leave out keys that the file it replaces has.
     * The doc replaces the files after it, except files in a locale that comes before its own locale,
     * because the doc is only a fallback for those files.
     * A key that is set, even to an empty value, is never replaced.
     *
     * @param array $files Files for the same slug in order of precedence, from getDocFiles()
     * @param string[] $locales The locales that were passed to getDocFiles()
     */
    private function inheritFrontMatter(array $docDatum, array $files, array $locales): array
    {
        $frontMatter = is_array($docDatum['frontMatter']) ? $docDatum['frontMatter'] : [];
        $localeRanks = array_flip(array_values($locales));
        $docLocaleRank = $localeRanks[$docDatum['locale']];
        $isAfterDoc = false;
        $hasChanged = false;
        foreach ($files as $file) {
            if ($file['filePath'] === $docDatum['filePath']) {
                $isAfterDoc = true;
                continue;
            }
            if (
                !$isAfterDoc
                || $localeRanks[$file['locale']] < $docLocaleRank
                || !is_array($file['frontMatter'])
            ) {
                continue;
            }
            foreach ($file['frontMatter'] as $key => $value) {
                if (
                    array_key_exists($key, $frontMatter)
                    || in_array($key, UserDocsManifest::UNINHERITED_FRONT_MATTER_KEYS, true)
                ) {
                    continue;
                }
                $frontMatter[$key] = $value;
                $hasChanged = true;
            }
        }
        if ($hasChanged) {
            $docDatum['frontMatter'] = $frontMatter;
        }
        return $docDatum;
    }

    /**
     * Get the key that identifies an extension from the value of "extends" in its frontmatter.
     * The key is the name of the module whose extension this is.
     * Returns null if the doc isn't an extension.
     */
    private function getExtensionKey(mixed $extends, string $module): ?string
    {
        if ($extends === false) {
            return null;
        }
        if ($extends === true) {
            return $module;
        }
        // Other values aren't module names, but they are converted so a warning can be logged
        return is_string($extends) ? $extends : var_export($extends, true);
    }

    /**
     * Get the slugs that are the parent of at least one of the docs, as keys of an array.
     */
    private function getParentSlugs(array $docData): array
    {
        $parentSlugs = [];
        foreach ($docData as $docDatum) {
            // Root docs have no parent
            if ($docDatum['parentSlug'] !== null) {
                $parentSlugs[$docDatum['parentSlug']] = true;
            }
        }
        return $parentSlugs;
    }

    /**
     * Add the extensions to a doc, so that extensions from lower priority modules come first.
     * The order uses the module the extension belongs to, so replacing an extension doesn't move it.
     *
     * A title from an extension in a higher priority module replaces the title of the doc,
     * unless the extension is in a lower fallback locale than the doc.
     *
     * Extensions aren't shown without the doc they extend. If there's no doc, the result is null,
     * or a placeholder for a root that has other docs in it.
     *
     * @param array|null $docDatum The doc, or null if only extensions have this slug
     * @param array $extensions The extensions for the doc, keyed by extension key
     * @param string[] $locales The locales in order of precedence
     * @param bool $hasChildDocs Whether other docs have this slug as their parent
     */
    private function addExtensions(?array $docDatum, array $extensions, array $locales, bool $hasChildDocs): ?array
    {
        if ($docDatum === null) {
            $extension = reset($extensions);
            if (!$extension || !$hasChildDocs || str_contains((string) $extension['slug'], '/')) {
                return null;
            }
            $placeholder = $this->createRootPlaceholder($extension);
            $placeholder['extensions'] = [];
            return $placeholder;
        }
        // Most docs have no extensions, so don't do the work below for them
        if (empty($extensions)) {
            $docDatum['extensions'] = [];
            return $docDatum;
        }
        uasort($extensions, fn (array $a, array $b) => $b['extensionPosition'] <=> $a['extensionPosition']);
        $moduleRanks = array_flip(array_keys($this->docData));
        $localeRanks = array_flip($locales);
        $titleRank = $moduleRanks[$docDatum['module']];
        foreach ($extensions as $extension) {
            $extensionRank = $moduleRanks[$extension['module']];
            if (
                trim($extension['frontMatter']['title'] ?? '') !== ''
                && $extensionRank < $titleRank
                && $localeRanks[$extension['locale']] <= $localeRanks[$docDatum['locale']]
            ) {
                $docDatum['title'] = $extension['title'];
                $titleRank = $extensionRank;
            }
        }
        $docDatum['extensions'] = $extensions;
        return $docDatum;
    }

    /**
     * Set the manifest properties from cached or newly built data, and clear the data worked out from them.
     * Properties that are missing or invalid in the data are reset, so empty data resets the manifest.
     *
     * @return bool True if the data was valid and the properties were set
     */
    protected function setManifestData(array $data): bool
    {
        $this->localisedDocData = [];
        $this->docDataByLocale = null;
        $this->localisedClassMap = [];
        $success = true;
        foreach ($this->cachedProperties as $property) {
            if (!isset($data[$property]) || !is_array($data[$property])) {
                $success = false;
                $value = [];
            } else {
                $value = $data[$property];
            }
            $this->$property = $value;
        }
        $this->hasManifestData = $success;
        // Manifest data cached by an older version of this module has no generation ID
        $generationID = $data['generationID'] ?? null;
        $this->manifestGenerationID = (is_string($generationID) && $generationID !== '') ? $generationID : null;
        return $success;
    }

    /**
     * Build the tree of links for the given doc data.
     *
     * @param array $docData Doc data keyed by slug, in the order it's shown in the tree
     */
    private function collateTreeData(array $docData): array
    {
        // Group docs by parent so each level is built without scanning every doc
        $roots = [];
        $childrenByParent = [];
        foreach ($docData as $slug => $docDatum) {
            $roots[explode('/', $slug)[0]] = true;
            if (str_contains($slug, '/')) {
                $childrenByParent[$docDatum['parentSlug']][] = $docDatum;
            }
        }
        $treeData = [];
        foreach (array_keys($roots) as $root) {
            $node = $this->getTreeNode($docData[$root]);
            $children = $this->collateTreeChildren($root, $childrenByParent);
            if (!empty($children)) {
                $node['children'] = $children;
            }
            $treeData[$root] = $node;
        }
        return $treeData;
    }

    /**
     * Build the tree nodes for the children of the given parent, including their own children.
     *
     * @param array $childrenByParent Doc data for each non-root doc, grouped by parent slug
     */
    private function collateTreeChildren(string $parentSlug, array $childrenByParent): array
    {
        $children = [];
        foreach ($childrenByParent[$parentSlug] ?? [] as $docDatum) {
            $node = $this->getTreeNode($docDatum);
            $grandchildren = $this->collateTreeChildren($docDatum['slug'], $childrenByParent);
            if (!empty($grandchildren)) {
                $node['children'] = $grandchildren;
            }
            $children[basename($docDatum['slug'])] = $node;
        }
        return $children;
    }

    private function getTreeNode(array $docDatum): array
    {
        return [
            'slug' => $docDatum['slug'],
            'title' => $docDatum['title'],
            'isIndex' => $docDatum['isIndex'],
            'hasContent' => $docDatum['hasContent'],
        ];
    }

    /**
     * Convert a file name to a human-readable title
     * - Strips numeric prefixes (01_, 02_, etc.)
     * - Converts underscores to spaces
     * - For index files, uses parent directory name
     */
    private function fileNameToTitle(string $fileName, string $filePath): string
    {
        // Remove file extension
        $name = pathinfo($fileName, PATHINFO_FILENAME);
        // Use directory name for index files
        if ($name === 'index') {
            $name = basename(dirname($filePath));
        }
        // Strip numeric prefixes
        $name = preg_replace('/^\d+_/', '', $name);
        // Convert underscores to spaces
        $name = preg_replace('/_/', ' ', $name);
        // Ensure sentence case, using mb_ functions to account for non-ASCII names
        $name = mb_strtolower($name);
        $name = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
        return $name;
    }

    private function extractOrderFromFilename(string $fileName): ?int
    {
        if (!preg_match('/^(\d+)_/', $fileName, $matches)) {
            return null;
        }
        return (int) $matches[1];
    }

    private function buildCache(): ?CacheInterface
    {
        if ($this->cache) {
            return $this->cache;
        }
        return Injector::inst()->get(CacheInterface::class . '.userdocsmanifest');
    }

    private function getDocRoots(): array
    {
        $roots = [];
        $modules = [];
        foreach (static::config()->get('documentation_roots') as $dir => $include) {
            if (is_int($dir)) {
                $dir = $include;
                $include = true;
            }
            if (!$include) {
                continue;
            }
            $fullPath = FilesystemPath::makeAbsolute(ModuleResourceLoader::singleton()->resolvePath($dir), BASE_PATH);
            $moduleName = ModuleLoader::inst()->getManifest()->getModuleByPath($fullPath)?->getName();
            if ($moduleName === null) {
                throw new LogicException("Documentation root '$dir' must reside inside a module");
            }
            if (in_array($moduleName, $modules)) {
                throw new LogicException(
                    "Each module must only have one documentation root. Multiple roots found for '$moduleName'"
                );
            }
            $modules[] = $moduleName;
            $roots[] = $fullPath;
        }
        return $roots;
    }
}
