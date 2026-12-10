<?php

namespace SilverStripe\UserDocs\Tests\Admin;

use ArrayObject;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use ReflectionProperty;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Manifest\Module;
use SilverStripe\Core\Manifest\ModuleLoader;
use SilverStripe\Core\Manifest\ModuleManifest;
use SilverStripe\Core\Path;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;
use SilverStripe\UserDocs\Admin\UserDocsManifest;
use SilverStripe\UserDocs\Tests\Admin\UserDocsAdminTest\TestUserDocsManifest;
use SilverStripe\UserDocs\Tests\DocClasses\BaseRecord;
use SilverStripe\UserDocs\Tests\DocClasses\ChildRecord;
use SilverStripe\UserDocs\Tests\DocClasses\OtherRecord;
use SilverStripe\UserDocs\Tests\DocClasses\ParentRecord;
use SilverStripe\UserDocs\Tests\ExtensionModulesTrait;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path as FilesystemPath;

class UserDocsManifestTest extends SapphireTest
{
    use ExtensionModulesTrait;

    private const MODULE = 'silverstripe/userdocs-admin';

    /**
     * Manifest built from the main fixture root. Building it scans the whole project,
     * so it's only done once and shared by tests that don't change how it's built.
     */
    private static ?UserDocsManifest $docsManifest = null;

    private static ?UserDocsManifest $localisationManifest = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep the real site's manifest cache out of it
        Injector::inst()->registerService(
            new Psr16Cache(new ArrayAdapter()),
            CacheInterface::class . '.userdocsmanifest'
        );
        i18n::config()->set('default_locale', 'en_US');
        i18n::set_locale('en_US');
    }

    protected function tearDown(): void
    {
        $this->popExtensionModules();
        parent::tearDown();
    }

    public function testHandleFile(): void
    {
        $docData = $this->getRawDocData($this->getDocsManifest())[static::MODULE]['en'];
        $fixturePath = $this->fixturePath('docs/en/01_getting_started');

        $this->assertSame([
            'order' => 1,
            'frontMatter' => ['title' => 'Start here'],
            'title' => 'Start here',
            'isExtension' => false,
            'extensionKey' => null,
            'isIndex' => true,
            'hasContent' => true,
            'fileName' => 'index.md',
            'filePath' => "$fixturePath/index.md",
            'module' => 'silverstripe/userdocs-admin',
            'locale' => 'en',
            'slug' => 'getting_started',
            'parentSlug' => null,
            'rootPathInModule' => 'tests/php/fixtures/docs',
            'pathFromLocale' => '01_getting_started/index.md',
        ], $docData['getting_started']);

        $this->assertSame([
            'order' => 1,
            'frontMatter' => null,
            'title' => 'First page',
            'isExtension' => false,
            'extensionKey' => null,
            'isIndex' => false,
            'hasContent' => true,
            'fileName' => '01_first_page.md',
            'filePath' => "$fixturePath/01_first_page.md",
            'module' => 'silverstripe/userdocs-admin',
            'locale' => 'en',
            'slug' => 'getting_started/first_page',
            'parentSlug' => 'getting_started',
            'rootPathInModule' => 'tests/php/fixtures/docs',
            'pathFromLocale' => '01_getting_started/01_first_page.md',
        ], $docData['getting_started/first_page']);

        $this->assertSame([
            'order' => 3,
            'frontMatter' => null,
            'title' => 'Nested section',
            'isExtension' => false,
            'extensionKey' => null,
            'isIndex' => true,
            'hasContent' => true,
            'fileName' => 'index.md',
            'filePath' => "$fixturePath/03_nested_section/index.md",
            'module' => 'silverstripe/userdocs-admin',
            'locale' => 'en',
            'slug' => 'getting_started/nested_section',
            'parentSlug' => 'getting_started',
            'rootPathInModule' => 'tests/php/fixtures/docs',
            'pathFromLocale' => '01_getting_started/03_nested_section/index.md',
        ], $docData['getting_started/nested_section']);
    }

    public function testHandleFileWithRootPathNamedLikeLocale(): void
    {
        $data = [];
        (new UserDocsManifest())->handleFile(
            $data,
            '01_page.md',
            $this->fixturePath('locale_name_in_root/fr/userhelp/en/01_section/01_page.md'),
            $this->fixturePath('locale_name_in_root/fr/userhelp')
        );

        $docDatum = $data['silverstripe/userdocs-admin']['en']['section/page'];
        $this->assertSame('tests/php/fixtures/locale_name_in_root/fr/userhelp', $docDatum['rootPathInModule']);
        $this->assertSame('01_section/01_page.md', $docDatum['pathFromLocale']);
    }

    public function testHandleFileInModuleWithDifferentPath(): void
    {
        // Like a module that is the project root, which is how CI runs this module's tests
        $manifest = new ModuleManifest(BASE_PATH);
        $manifest->addModule($this->fixturePath('renamed_module'));
        ModuleLoader::inst()->pushManifest($manifest);
        $data = [];
        try {
            (new UserDocsManifest())->handleFile(
                $data,
                '01_page.md',
                $this->fixturePath('renamed_module/docs/en/01_section/01_page.md'),
                $this->fixturePath('renamed_module/docs')
            );
        } finally {
            ModuleLoader::inst()->popManifest();
        }

        $docDatum = $data['test/renamed-module']['en']['section/page'];
        $this->assertSame('docs', $docDatum['rootPathInModule']);
        $this->assertSame('01_section/01_page.md', $docDatum['pathFromLocale']);
    }

    public static function provideHandleFileExtends(): array
    {
        return [
            'boolean true uses the module as the key' => [
                'fileName' => 'bool_true.md',
                'expectedIsExtension' => true,
                'expectedKey' => 'silverstripe/userdocs-admin',
            ],
            'boolean false' => [
                'fileName' => 'bool_false.md',
                'expectedIsExtension' => false,
                'expectedKey' => null,
            ],
            'no extends key' => [
                'fileName' => 'missing.md',
                'expectedIsExtension' => false,
                'expectedKey' => null,
            ],
            'module name' => [
                'fileName' => 'module_name.md',
                'expectedIsExtension' => true,
                'expectedKey' => 'test/module-two',
            ],
            // Strings are keys, even if they look like booleans.
            // Keys that aren't installed modules are dropped when the manifest is built.
            'string "true"' => [
                'fileName' => 'string_true.md',
                'expectedIsExtension' => true,
                'expectedKey' => 'true',
            ],
            'empty string' => [
                'fileName' => 'empty_string.md',
                'expectedIsExtension' => true,
                'expectedKey' => '',
            ],
            'number' => [
                'fileName' => 'number.md',
                'expectedIsExtension' => true,
                'expectedKey' => '1',
            ],
            // YAML 1.2 reads "yes" as a string, even if the yaml PHP extension is installed
            'yes' => [
                'fileName' => 'yes.md',
                'expectedIsExtension' => true,
                'expectedKey' => 'yes',
            ],
        ];
    }

    #[DataProvider('provideHandleFileExtends')]
    public function testHandleFileExtends(string $fileName, bool $expectedIsExtension, ?string $expectedKey): void
    {
        $data = [];
        UserDocsManifest::create()->handleFile(
            $data,
            $fileName,
            $this->fixturePath("extends_values/en/01_section/$fileName"),
            $this->fixturePath('extends_values')
        );

        $docDatum = $data['silverstripe/userdocs-admin']['en']['section/' . basename($fileName, '.md')];
        $this->assertSame($expectedIsExtension, $docDatum['isExtension']);
        $this->assertSame($expectedKey, $docDatum['extensionKey']);
    }

    public function testHandleFileWithFrontMatterOnly(): void
    {
        $docData = $this->getRawDocData($this->getDocsManifest())[static::MODULE]['en'];

        $this->assertSame('Title only', $docData['title_only']['title']);
        $this->assertFalse($docData['title_only']['hasContent']);
    }

    public function testHandleFileWithBlankTitle(): void
    {
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('blank_title')], true);
        $titles = array_column($this->getRawDocData($manifest)[static::MODULE]['en'], 'title', 'fileName');

        $this->assertSame('Section', $titles['index.md']);
        $this->assertSame('Empty title', $titles['empty_title.md']);
        $this->assertSame('Padded title', $titles['padded_title.md']);
    }

    public function testFileNameToTitle(): void
    {
        $docData = $this->getRawDocData($this->getDocsManifest())[static::MODULE]['fr'];
        $titles = array_column($docData, 'title', 'fileName');

        $this->assertSame('Étapes suivantes', $titles['03_étapes_suivantes.md']);
        $this->assertSame('Été indien', $titles['04_ÉTÉ_INDIEN.md']);
    }

    public static function provideGetSlugForPath(): array
    {
        return [
            'file' => [
                'path' => '01_section/02_page.md',
                'isRootDir' => false,
                'expected' => 'section/page',
            ],
            'index file' => [
                'path' => '01_section/03_sub_section/index.md',
                'isRootDir' => false,
                'expected' => 'section/sub_section',
            ],
            'file without numeric prefixes' => [
                'path' => 'section/page.md',
                'isRootDir' => false,
                'expected' => 'section/page',
            ],
            'non-ASCII capitals are lowercased' => [
                'path' => '01_getting_started/04_ÉTÉ_INDIEN.md',
                'isRootDir' => false,
                'expected' => 'getting_started/été_indien',
            ],
            'index file without a directory' => [
                'path' => 'index.md',
                'isRootDir' => false,
                'expected' => '.',
            ],
            'index file in the current directory' => [
                'path' => './index.md',
                'isRootDir' => false,
                'expected' => '.',
            ],
            'decomposed accents are composed' => [
                // "e" followed by a combining acute accent
                'path' => "01_section/e\u{301}te\u{301}.md",
                'isRootDir' => false,
                'expected' => "section/\u{e9}t\u{e9}",
            ],
            'decomposed capital accents are composed and lowercased' => [
                'path' => "01_E\u{301}TE\u{301}",
                'isRootDir' => true,
                'expected' => "\u{e9}t\u{e9}",
            ],
            'file without a directory' => [
                'path' => '02_page.md',
                'isRootDir' => false,
                'expected' => 'page',
            ],
            'root directory' => [
                'path' => '01_section',
                'isRootDir' => true,
                'expected' => 'section',
            ],
            // Links to the index file of the folder the linking doc is in
            'index file without a directory' => [
                'path' => 'index.md',
                'isRootDir' => false,
                'expected' => '.',
            ],
            'index file in the current directory' => [
                'path' => './index.md',
                'isRootDir' => false,
                'expected' => '.',
            ],
            'index file in the parent directory' => [
                'path' => '../index.md',
                'isRootDir' => false,
                'expected' => '..',
            ],
        ];
    }

    #[DataProvider('provideGetSlugForPath')]
    public function testGetSlugForPath(string $path, bool $isRootDir, string $expected): void
    {
        $this->assertSame($expected, UserDocsManifest::create()->getSlugForPath($path, $isRootDir));
    }

    public function testRegenerateScansOnlyRegisteredRoot(): void
    {
        // fixtures/docs_sibling shares a prefix with fixtures/docs but isn't registered,
        // so its files must not show up (e.g. as a bogus "_sibling" locale)
        $this->assertEqualsCanonicalizing(
            ['en', 'fr', 'fr_CA'],
            array_keys($this->getRawDocData($this->getDocsManifest())[static::MODULE])
        );
    }

    public static function provideGetLocalisedDocDataSortsByLocalisedTitle(): array
    {
        return [
            // "Car" and "House"
            'English' => [
                'locale' => 'en_US',
                'expected' => ['section', 'section/car', 'section/house'],
            ],
            // "Maison" and "Voiture"
            'French' => [
                'locale' => 'fr_FR',
                'expected' => ['section', 'section/house', 'section/car'],
            ],
        ];
    }

    #[DataProvider('provideGetLocalisedDocDataSortsByLocalisedTitle')]
    public function testGetLocalisedDocDataSortsByLocalisedTitle(string $locale, array $expected): void
    {
        i18n::set_locale($locale);
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('localised_sorting')], true);

        $this->assertSame($expected, array_keys($manifest->getLocalisedDocData()));
    }

    public function testGetLocalisedDocDataSortsWithLocaleRules(): void
    {
        i18n::set_locale('fr_FR');
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('sorting')], true);

        // Files come before folders when neither has a prefix. Case and accents don't affect the order.
        $this->assertSame([
            'section',
            'section/apple',
            'section/banane',
            'section/étapes',
            'section/zèbre',
            'section/été',
            'section/zoo',
        ], array_keys($manifest->getLocalisedDocData()));
    }

    public function testGetLocalisedTreeDataRootOrder(): void
    {
        $tree = $this->getDocsManifest()->getLocalisedTreeData();

        $this->assertSame(['getting_started', 'no_index', 'title_only'], array_keys($tree));
    }

    public function testGetLocalisedTreeData(): void
    {
        $tree = $this->getDocsManifest()->getLocalisedTreeData();

        // Prefixed docs, then unprefixed files sorted by title (from the front matter if set)
        $this->assertSame([
            'slug' => 'getting_started',
            'title' => 'Start here',
            'isIndex' => true,
            'hasContent' => true,
            'children' => [
                'first_page' => [
                    'slug' => 'getting_started/first_page',
                    'title' => 'First page',
                    'isIndex' => false,
                    'hasContent' => true,
                ],
                'second_page' => [
                    'slug' => 'getting_started/second_page',
                    'title' => 'Second page',
                    'isIndex' => false,
                    'hasContent' => true,
                ],
                'nested_section' => [
                    'slug' => 'getting_started/nested_section',
                    'title' => 'Nested section',
                    'isIndex' => true,
                    'hasContent' => true,
                    'children' => [
                        'child_page' => [
                            'slug' => 'getting_started/nested_section/child_page',
                            'title' => 'Child page',
                            'isIndex' => false,
                            'hasContent' => true,
                        ],
                    ],
                ],
                'zebra' => [
                    'slug' => 'getting_started/zebra',
                    'title' => 'Aardvark',
                    'isIndex' => false,
                    'hasContent' => true,
                ],
                'apple' => [
                    'slug' => 'getting_started/apple',
                    'title' => 'Apple',
                    'isIndex' => false,
                    'hasContent' => true,
                ],
            ],
        ], $tree['getting_started']);
    }

    public static function provideGetLocalisedTreeDataWithExtensionTitle(): array
    {
        return [
            'extension in higher priority module' => [
                'moduleNames' => ['two', 'one'],
                'expectedTitle' => 'Extended page',
            ],
            'extension in lower priority module' => [
                'moduleNames' => ['one', 'two'],
                'expectedTitle' => 'Page',
            ],
        ];
    }

    #[DataProvider('provideGetLocalisedTreeDataWithExtensionTitle')]
    public function testGetLocalisedTreeDataWithExtensionTitle(array $moduleNames, string $expectedTitle): void
    {
        $tree = $this->regenerateWithExtensionModules($moduleNames)->getLocalisedTreeData();

        $this->assertSame($expectedTitle, $tree['section']['children']['page']['title']);
    }

    public function testGetLocalisedTreeDataWithBlankExtensionTitle(): void
    {
        $tree = $this->regenerateWithExtensionModules(['two', 'one'])->getLocalisedTreeData();

        $this->assertSame('Original title', $tree['section']['children']['blank_extension_title']['title']);
    }

    public function testGetLocalisedTreeDataWithTranslatedExtensionTitle(): void
    {
        i18n::set_locale('fr_FR');

        $tree = $this->regenerateWithExtensionModules(['two', 'one'])->getLocalisedTreeData();

        // Module two's French extension comes after module one's page, so its title is used
        $this->assertSame('Page étendue', $tree['section']['children']['page']['title']);
    }

    public static function provideGetLocalisedTreeDataWithFallbackExtensionTitle(): array
    {
        return [
            'extension in the same locale as the page' => [
                'locale' => 'en_US',
                'expectedTitle' => 'More page',
            ],
            'extension in a fallback locale of the page' => [
                'locale' => 'fr_FR',
                'expectedTitle' => 'Page',
            ],
        ];
    }

    #[DataProvider('provideGetLocalisedTreeDataWithFallbackExtensionTitle')]
    public function testGetLocalisedTreeDataWithFallbackExtensionTitle(string $locale, string $expectedTitle): void
    {
        i18n::set_locale($locale);

        $tree = $this->regenerateWithExtensionModules(['three', 'one'])->getLocalisedTreeData();

        // Module three's extension only has English, so its title doesn't replace the title of the French page
        $this->assertSame($expectedTitle, $tree['section']['children']['page']['title']);
    }

    public function testGetLocalisedTreeDataRootWithoutIndex(): void
    {
        $root = $this->getDocsManifest()->getLocalisedTreeData()['no_index'];

        $this->assertSame('no_index', $root['slug'] ?? null);
        $this->assertSame('No index', $root['title'] ?? null);
        $this->assertFalse($root['hasContent'] ?? null);
        $this->assertSame(['some_page'], array_keys($root['children']));
    }

    public function testRegenerateSkipsNumericRoots(): void
    {
        $warnings = $this->captureWarnings();
        $fixturePath = $this->fixturePath('invalid_slugs/en');
        $manifest = new UserDocsManifest();

        $manifest->regenerate([$this->fixturePath('invalid_slugs')], true);

        // Only root folder names that are numbers are invalid. Numbers in other names are valid.
        $this->assertSame(['release_2024', 'release_2024/2024'], array_keys($manifest->getDocData('en')));
        // All docs in a numeric root are skipped, also docs in a root without an index file
        $skippedFiles = [
            '01_0/some_page.md',
            '01_2024/index.md',
            '01_2024/01_release_notes.md',
            '10/index.md',
            '10.0/index.md',
            '1e1/index.md',
        ];
        $expectedWarnings = [];
        foreach ($skippedFiles as $file) {
            $filePath = Path::join($fixturePath, $file);
            $expectedWarnings[] = "Documentation at $filePath is skipped,"
                . ' because the name of its root folder is a number';
        }
        $this->assertEqualsCanonicalizing($expectedWarnings, $warnings->getArrayCopy());
    }

    public static function provideRegenerateInvalidPaths(): array
    {
        // Paths are relative to the "release_2024" root, whose slug has 13 characters with the "/"
        return [
            'colon' => [
                'path' => '02_a:b.md',
                'slug' => 'release_2024/a:b',
                'expectedReason' => 'its path contains ":"',
            ],
            'slug longer than 255 characters' => [
                'path' => '03_' . str_repeat('a', 200) . '/01_' . str_repeat('b', 42) . '.md',
                'slug' => 'release_2024/' . str_repeat('a', 200) . '/' . str_repeat('b', 42),
                'expectedReason' => 'its path is longer than 255 characters'
                    . ' without numeric prefixes and the file extension',
            ],
            // Numeric prefixes and the file extension aren't part of the slug
            'slug of 255 characters' => [
                'path' => '03_' . str_repeat('a', 200) . '/01_' . str_repeat('b', 41) . '.md',
                'slug' => 'release_2024/' . str_repeat('a', 200) . '/' . str_repeat('b', 41),
                'expectedReason' => null,
            ],
            // The length is in characters, not bytes
            'slug of 255 multibyte characters' => [
                'path' => '03_' . str_repeat('a', 200) . '/01_' . str_repeat('é', 41) . '.md',
                'slug' => 'release_2024/' . str_repeat('a', 200) . '/' . str_repeat('é', 41),
                'expectedReason' => null,
            ],
        ];
    }

    #[DataProvider('provideRegenerateInvalidPaths')]
    public function testRegenerateInvalidPaths(string $path, string $slug, ?string $expectedReason): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows doesn\'t allow ":" in file names or long paths by default.');
        }
        $warnings = $this->captureWarnings();
        // Make the files when the test runs, because files with these paths can't be checked out on Windows
        $rootPath = $this->fixturePath('invalid_slugs/en/02_release_2024');
        $filePath = Path::join($rootPath, $path);
        $filesystem = new Filesystem();
        $filesystem->dumpFile($filePath, "# Page\n\nContent.\n");
        try {
            $manifest = new UserDocsManifest();
            $manifest->regenerate([$this->fixturePath('invalid_slugs')], true);
        } finally {
            $filesystem->remove(Path::join($rootPath, explode('/', $path)[0]));
        }

        if ($expectedReason === null) {
            $this->assertArrayHasKey($slug, $manifest->getDocData('en'));
            $this->assertEmpty(array_filter(
                $warnings->getArrayCopy(),
                fn (string $warning) => str_starts_with($warning, "Documentation at $filePath ")
            ));
        } else {
            $this->assertArrayNotHasKey($slug, $manifest->getDocData('en'));
            $this->assertContains(
                "Documentation at $filePath is skipped, because $expectedReason",
                $warnings->getArrayCopy()
            );
        }
    }

    public static function provideGetLocalisedTreeDataSortOrder(): array
    {
        return [
            'prefixed docs and an unprefixed folder' => [
                'root' => 'section_a',
                'expected' => [
                    'section_a/file',
                    // Folders come before files with the same prefix
                    'section_a/folder',
                    'section_a/same',
                    // Files with the same prefix are sorted by title
                    'section_a/a',
                    'section_a/b',
                    'section_a/zfolder',
                ],
            ],
            'unprefixed files and a prefixed folder' => [
                'root' => 'section_b',
                'expected' => [
                    // Prefixed docs come before unprefixed docs, even when the prefixed doc is a folder
                    'section_b/folder',
                    // Version numbers and numbers are compared by value
                    'section_b/1.9.0',
                    'section_b/1.10.0',
                    'section_b/9',
                    'section_b/10',
                    // Titles are not case sensitive
                    'section_b/afile',
                    'section_b/bfile',
                    // Files come before folders when neither has a prefix
                    'section_b/cfolder',
                ],
            ],
            'titles from frontmatter' => [
                'root' => 'section_c',
                'expected' => [
                    // "Alpha" and "Beta" have the same prefix
                    'section_c/b',
                    'section_c/a',
                    // "Apple" and "Zebra"
                    'section_c/zzz',
                    'section_c/aaa',
                    // "Bee" and "Yak"
                    'section_c/zfolder',
                    'section_c/afolder',
                ],
            ],
        ];
    }

    #[DataProvider('provideGetLocalisedTreeDataSortOrder')]
    public function testGetLocalisedTreeDataSortOrder(string $root, array $expected): void
    {
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('sort_order')], true);
        $children = $manifest->getLocalisedTreeData()[$root]['children'] ?? [];

        $this->assertSame($expected, array_column($children, 'slug'));
    }

    public static function provideGetLocalisedTreeDataSortOrderIgnoresInputOrder(): array
    {
        $folder = 'section_d/folder';
        $file = 'section_d/file';
        $unprefixed = 'section_d/unprefixed';
        return [
            'folder, file, unprefixed' => [
                'inputOrder' => [$folder, $file, $unprefixed],
            ],
            'folder, unprefixed, file' => [
                'inputOrder' => [$folder, $unprefixed, $file],
            ],
            'file, folder, unprefixed' => [
                'inputOrder' => [$file, $folder, $unprefixed],
            ],
            'file, unprefixed, folder' => [
                'inputOrder' => [$file, $unprefixed, $folder],
            ],
            'unprefixed, folder, file' => [
                'inputOrder' => [$unprefixed, $folder, $file],
            ],
            'unprefixed, file, folder' => [
                'inputOrder' => [$unprefixed, $file, $folder],
            ],
        ];
    }

    #[DataProvider('provideGetLocalisedTreeDataSortOrderIgnoresInputOrder')]
    public function testGetLocalisedTreeDataSortOrderIgnoresInputOrder(array $inputOrder): void
    {
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('sort_order')], true);
        $docData = $this->getRawDocData($manifest);
        $localeData = $docData[self::MODULE]['en'];
        $reordered = ['section_d' => $localeData['section_d']];
        foreach ($inputOrder as $slug) {
            $reordered[$slug] = $localeData[$slug];
        }
        $docData[self::MODULE]['en'] = $reordered;
        (new ReflectionProperty(UserDocsManifest::class, 'docData'))->setValue($manifest, $docData);

        $children = $manifest->getLocalisedTreeData()['section_d']['children'] ?? [];

        $this->assertSame(
            ['section_d/folder', 'section_d/file', 'section_d/unprefixed'],
            array_column($children, 'slug')
        );
    }

    public static function provideGetLocalisedDocData(): array
    {
        return [
            'default locale' => [
                'locale' => 'en_US',
                'defaultLocale' => 'en_US',
                'expectedRootTitle' => 'Start here',
                'expectedSecondPageTitle' => 'Second page',
            ],
            'falls back to primary language' => [
                'locale' => 'fr_FR',
                'defaultLocale' => 'en_US',
                'expectedRootTitle' => 'Commencer',
                'expectedSecondPageTitle' => 'Deuxième page',
            ],
            'full locale overrides primary language' => [
                'locale' => 'fr_CA',
                'defaultLocale' => 'en_US',
                'expectedRootTitle' => 'Commencer (Canada)',
                'expectedSecondPageTitle' => 'Deuxième page',
            ],
            'falls back to default locale language' => [
                'locale' => 'de_DE',
                'defaultLocale' => 'fr_FR',
                'expectedRootTitle' => 'Commencer',
                'expectedSecondPageTitle' => 'Deuxième page',
            ],
            'falls back to full default locale' => [
                'locale' => 'de_DE',
                'defaultLocale' => 'fr_CA',
                'expectedRootTitle' => 'Commencer (Canada)',
                'expectedSecondPageTitle' => 'Deuxième page',
            ],
            'english user locale overrides non-english default locale' => [
                'locale' => 'en_NZ',
                'defaultLocale' => 'fr_FR',
                'expectedRootTitle' => 'Start here',
                'expectedSecondPageTitle' => 'Second page',
            ],
            'user locale language overrides full default locale' => [
                'locale' => 'fr_FR',
                'defaultLocale' => 'fr_CA',
                'expectedRootTitle' => 'Commencer',
                'expectedSecondPageTitle' => 'Deuxième page',
            ],
        ];
    }

    #[DataProvider('provideGetLocalisedDocData')]
    public function testGetLocalisedDocData(
        string $locale,
        string $defaultLocale,
        string $expectedRootTitle,
        string $expectedSecondPageTitle
    ): void {
        i18n::config()->set('default_locale', $defaultLocale);
        i18n::set_locale($locale);

        $docData = $this->getDocsManifest()->getLocalisedDocData();

        $this->assertSame($expectedRootTitle, $docData['getting_started']['title']);
        $this->assertSame($expectedSecondPageTitle, $docData['getting_started/second_page']['title']);
        // Pages with no translation always fall back to English
        $this->assertSame('First page', $docData['getting_started/first_page']['title']);
    }

    public function testGetLocalisedDocDataWithoutDocs(): void
    {
        // No documentation roots is the default configuration
        $manifest = new UserDocsManifest();
        $manifest->regenerate([], false);

        $this->assertSame([], $manifest->getLocalisedDocData());
        $this->assertSame([], $manifest->getLocalisedTreeData());
    }

    public static function provideGetBreadcrumbs(): array
    {
        return [
            'root' => [
                'locale' => 'en_US',
                'slug' => 'getting_started',
                'expected' => [],
            ],
            'nested page' => [
                'locale' => 'en_US',
                'slug' => 'getting_started/nested_section/child_page',
                'expected' => [
                    ['title' => 'Start here', 'href' => 'base/docs/getting_started'],
                    ['title' => 'Nested section', 'href' => 'base/docs/getting_started/nested_section'],
                ],
            ],
            // The page has no French translation, but its parent does
            'translated ancestor' => [
                'locale' => 'fr_FR',
                'slug' => 'getting_started/first_page',
                'expected' => [
                    ['title' => 'Commencer', 'href' => 'base/docs/getting_started'],
                ],
            ],
            'ancestor without content' => [
                'locale' => 'en_US',
                'slug' => 'no_index/some_page',
                'expected' => [
                    ['title' => 'No index', 'href' => null],
                ],
            ],
        ];
    }

    #[DataProvider('provideGetBreadcrumbs')]
    public function testGetBreadcrumbs(string $locale, string $slug, array $expected): void
    {
        i18n::set_locale($locale);

        $breadcrumbs = $this->getDocsManifest()->getBreadcrumbs($slug, 'base/docs');

        $this->assertSame($expected, $breadcrumbs);
    }

    public function testGetBreadcrumbsEncodesSlugs(): void
    {
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('special_chars')], true);

        $breadcrumbs = $manifest->getBreadcrumbs('section/c# & 100%/page', 'base/docs');

        $this->assertSame([
            ['title' => 'Section', 'href' => 'base/docs/section'],
            ['title' => 'C# & 100%', 'href' => 'base/docs/section/c%23%20%26%20100%25'],
        ], $breadcrumbs);
    }

    public static function provideEncodeSlug(): array
    {
        return [
            'plain slug' => [
                'slug' => 'section/page',
                'expected' => 'section/page',
            ],
            'characters with a meaning in URLs' => [
                'slug' => 'section/c# & 100%?',
                'expected' => 'section/c%23%20%26%20100%25%3F',
            ],
            'non-ASCII characters' => [
                'slug' => 'section/été',
                'expected' => 'section/%C3%A9t%C3%A9',
            ],
            'dots' => [
                'slug' => 'section/release.notes',
                'expected' => 'section/release%2Enotes',
            ],
            'relative path segments' => [
                'slug' => '../section/.',
                'expected' => '../section/.',
            ],
        ];
    }

    #[DataProvider('provideEncodeSlug')]
    public function testEncodeSlug(string $slug, string $expected): void
    {
        $this->assertSame($expected, UserDocsManifest::encodeSlug($slug));
    }

    public static function provideGetSlugFromUrlPath(): array
    {
        return [
            'plain path' => [
                'path' => 'section/page',
                'expected' => 'section/page',
            ],
            'encoded characters' => [
                'path' => 'section/c%23%20%26%20100%25%3F',
                'expected' => 'section/c# & 100%?',
            ],
            'encoded dots' => [
                'path' => 'section/release%2Enotes',
                'expected' => 'section/release.notes',
            ],
            'query string' => [
                'path' => 'section/page?a=b#anchor',
                'expected' => 'section/page',
            ],
            'anchor' => [
                'path' => 'section/page#anchor?a=b',
                'expected' => 'section/page',
            ],
            'decomposed characters' => [
                'path' => 'section/' . rawurlencode("e\u{301}te\u{301}"),
                'expected' => 'section/été',
            ],
        ];
    }

    #[DataProvider('provideGetSlugFromUrlPath')]
    public function testGetSlugFromUrlPath(string $path, string $expected): void
    {
        $this->assertSame($expected, UserDocsManifest::getSlugFromUrlPath($path));
    }

    public function testGetBreadcrumbsUnknownSlug(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->getDocsManifest()->getBreadcrumbs('not_a_page', 'base/docs');
    }

    public function testGetLocalisedDocDataWithTranslationWithoutRootIndex(): void
    {
        i18n::set_locale('fr_FR');
        $manifest = $this->getLocalisationManifest();

        // fr/01_section has pages but no index.md, so only en/01_section/index.md describes the root
        $docData = $manifest->getLocalisedDocData()['section'];
        $this->assertSame('Section overview', $docData['title']);
        $this->assertTrue($docData['hasContent']);
        $treeNode = $manifest->getLocalisedTreeData()['section'];
        $this->assertSame('Section overview', $treeNode['title']);
        $this->assertTrue($treeNode['hasContent']);
    }

    public static function provideGetLocalisedDocDataWithExtension(): array
    {
        return [
            'extension in higher priority module' => [
                'moduleNames' => ['two', 'one'],
            ],
            'extension in lower priority module' => [
                'moduleNames' => ['one', 'two'],
            ],
        ];
    }

    #[DataProvider('provideGetLocalisedDocDataWithExtension')]
    public function testGetLocalisedDocDataWithExtension(array $moduleNames): void
    {
        $docDatum = $this->regenerateWithExtensionModules($moduleNames)->getLocalisedDocData()['section/page'];

        // The original stays the main doc whichever module has the higher priority
        $this->assertSame($this->extensionDocPath('one', '01_page.md'), $docDatum['filePath']);
        $this->assertSame(
            [$this->extensionDocPath('two', '01_page.md')],
            array_column($docDatum['extensions'], 'filePath')
        );
    }

    public function testGetLocalisedDocDataWithMultipleExtensions(): void
    {
        $docDatum = $this->regenerateWithExtensionModules(['two', 'three', 'one'])
            ->getLocalisedDocData()['section/page'];

        // Extensions are in the reverse of the ModuleManifest order, i.e. lowest priority first
        $extensionModules = ['test/module-three', 'test/module-two'];
        $manifestOrder = array_map(
            fn (Module $module) => $module->getName(),
            array_values(ModuleLoader::inst()->getManifest()->getModules())
        );
        $expectedOrder = array_values(array_reverse(array_intersect($manifestOrder, $extensionModules)));
        $this->assertSame($expectedOrder, array_column($docDatum['extensions'], 'module'));
    }

    public static function provideGetLocalisedDocDataWithExtensionWithoutOriginal(): array
    {
        return [
            'extension with content' => [
                'slug' => 'section/extension_only',
            ],
            'extension without content' => [
                'slug' => 'section/empty_extension_only',
            ],
            'extension of a module that does not have the page' => [
                'slug' => 'section/unused_extension_only',
            ],
        ];
    }

    #[DataProvider('provideGetLocalisedDocDataWithExtensionWithoutOriginal')]
    public function testGetLocalisedDocDataWithExtensionWithoutOriginal(string $slug): void
    {
        $docData = $this->regenerateWithExtensionModules(['two', 'one'])->getLocalisedDocData();

        // Extensions are never shown as a page
        $this->assertArrayNotHasKey($slug, $docData);
    }

    public function testGetLocalisedDocDataWithOverrideAfterExtension(): void
    {
        $docDatum = $this->regenerateWithExtensionModules(['four', 'two', 'one'])
            ->getLocalisedDocData()['section/page'];

        // Module four replaces the original, but extensions from other modules are kept
        $this->assertSame($this->extensionDocPath('four', '01_page.md'), $docDatum['filePath']);
        $this->assertSame(
            [$this->extensionDocPath('two', '01_page.md')],
            array_column($docDatum['extensions'], 'filePath')
        );
    }

    public function testGetLocalisedDocDataWithOverriddenExtension(): void
    {
        $docDatum = $this->regenerateWithExtensionModules(['three', 'two', 'one'])
            ->getLocalisedDocData()['section/overridden'];

        // Module three's file replaces module two's extension
        $this->assertSame(['test/module-two'], array_keys($docDatum['extensions']));
        $this->assertSame(
            $this->extensionDocPath('three', '06_overridden.md'),
            $docDatum['extensions']['test/module-two']['filePath']
        );
    }

    public function testGetLocalisedDocDataWithOverriddenExtensionFromLowerPriorityModule(): void
    {
        $docDatum = $this->regenerateWithExtensionModules(['two', 'three', 'one'])
            ->getLocalisedDocData()['section/overridden'];

        // Module three has a lower priority than module two, so it can't replace module two's extension
        $this->assertSame(
            $this->extensionDocPath('two', '06_overridden.md'),
            $docDatum['extensions']['test/module-two']['filePath']
        );
    }

    public function testGetLocalisedDocDataWithRemovedExtension(): void
    {
        $docDatum = $this->regenerateWithExtensionModules(['three', 'two', 'one'])
            ->getLocalisedDocData()['section/removed'];

        // An override without content takes the place of the extension, so there's nothing to show
        $extension = $docDatum['extensions']['test/module-two'];
        $this->assertSame($this->extensionDocPath('three', '07_removed.md'), $extension['filePath']);
        $this->assertFalse($extension['hasContent']);
    }

    public function testGetLocalisedDocDataWithExtensionKeyOrder(): void
    {
        $docDatum = $this->regenerateWithExtensionModules(['three', 'four', 'two', 'one'])
            ->getLocalisedDocData()['section/overridden'];

        // Module three's override is ordered as module two's extension, so it comes before module four's
        $this->assertSame(['test/module-two', 'test/module-four'], array_keys($docDatum['extensions']));
    }

    public static function provideRegenerateWithUnusedExtensionKey(): array
    {
        return [
            'module that isn\'t installed' => [
                'slug' => 'section/uninstalled',
                'fileName' => '09_uninstalled.md',
                'expectWarning' => false,
            ],
            'not a module name' => [
                'slug' => 'section/invalid_key',
                'fileName' => '08_invalid_key.md',
                'expectWarning' => true,
            ],
        ];
    }

    #[DataProvider('provideRegenerateWithUnusedExtensionKey')]
    public function testRegenerateWithUnusedExtensionKey(
        string $slug,
        string $fileName,
        bool $expectWarning
    ): void {
        $warnings = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message) use (&$warnings) {
            $warnings[] = $message;
        });
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $state = $this->getRawDocData($this->regenerateWithExtensionModules(['two', 'one']));

        // The extension isn't used, but only a value that isn't a module name is reported
        $this->assertArrayNotHasKey($slug, $state['test/module-two']['en']);
        $filePath = $this->extensionDocPath('two', $fileName);
        $this->assertSame(
            $expectWarning,
            in_array(
                "Documentation at $filePath has \"extends: my custom key\", which isn't a module name",
                $warnings
            )
        );
    }

    public static function provideRegenerateWithUnusedRootExtension(): array
    {
        return [
            'extension of a module that is not installed' => [
                'fixture' => 'unused_root_extension',
            ],
            'extension without an original' => [
                'fixture' => 'root_extension_without_original',
            ],
        ];
    }

    #[DataProvider('provideRegenerateWithUnusedRootExtension')]
    public function testRegenerateWithUnusedRootExtension(string $fixture): void
    {
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath($fixture)], true);

        // The root's index.md isn't used, but the root is still there for its other docs
        $this->assertSame([
            'slug' => 'section',
            'title' => 'Section',
            'isIndex' => false,
            'hasContent' => false,
            'children' => [
                'page' => [
                    'slug' => 'section/page',
                    'title' => 'Page',
                    'isIndex' => false,
                    'hasContent' => true,
                ],
            ],
        ], $manifest->getLocalisedTreeData()['section']);
    }

    public function testGetLocalisedDocDataWithRootExtensionWithoutDocs(): void
    {
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('root_extension_without_docs')], true);

        // No other doc needs the root, so it isn't added as a placeholder
        $this->assertSame([], $manifest->getLocalisedDocData());
        $this->assertSame([], $manifest->getDocData('en'));
    }

    public function testRegenerateWithExtensionWithoutContent(): void
    {
        $warnings = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message) use (&$warnings) {
            $warnings[] = $message;
        });
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $this->regenerateWithExtensionModules(['three', 'two', 'one']);

        // Extensions without content are allowed, but a page without content is still reported
        $this->assertSame(
            ['Documentation at ' . $this->extensionDocPath('one', '04_empty_original.md') . ' has no content'],
            array_values(array_filter($warnings, fn (string $warning) => str_ends_with($warning, 'has no content')))
        );
    }

    public function testGetLocalisedDocDataWithOverriddenExtensionAndTranslation(): void
    {
        i18n::set_locale('fr_FR');

        $docDatum = $this->regenerateWithExtensionModules(['three', 'two', 'one'])
            ->getLocalisedDocData()['section/overridden'];

        // Module three has priority, so its English override is used instead of module two's French extension
        $this->assertSame(
            $this->extensionDocPath('three', '06_overridden.md'),
            $docDatum['extensions']['test/module-two']['filePath']
        );
    }

    public function testGetLocalisedDocDataWithTranslatedExtension(): void
    {
        i18n::set_locale('fr_FR');

        $docDatum = $this->regenerateWithExtensionModules(['three', 'two', 'one'])
            ->getLocalisedDocData()['section/page'];

        // The page and module two's extension are translated, but module three's extension falls back to English
        $this->assertSame($this->extensionDocPath('one', '01_page.md', 'fr'), $docDatum['filePath']);
        $this->assertSame(
            [
                'test/module-two' => $this->extensionDocPath('two', '01_page.md', 'fr'),
                'test/module-three' => $this->extensionDocPath('three', '01_page.md'),
            ],
            array_map(fn (array $extension) => $extension['filePath'], $docDatum['extensions'])
        );
    }

    public function testGetLocalisedDocDataWithExtensionTranslatedByAnotherModule(): void
    {
        i18n::set_locale('fr_FR');

        $docDatum = $this->regenerateWithExtensionModules(['four', 'three', 'two', 'one'])
            ->getLocalisedDocData()['section/page'];

        // Module four has a French translation of module three's extension
        $this->assertSame(
            $this->extensionDocPath('four', '01_page.md', 'fr'),
            $docDatum['extensions']['test/module-three']['filePath']
        );
    }

    public function testRegenerateWithFileDirectlyUnderLocale(): void
    {
        $manifest = new UserDocsManifest();
        $fixturePath = $this->fixturePath('invalid');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'User documentation files must have at least one directory between the locale and file.'
        );

        $manifest->regenerate([$fixturePath], true);
    }

    public function testRegenerateWithPageWithoutContent(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with('Documentation at ' . $this->fixturePath('no_content/en/section/empty.md') . ' has no content');
        Injector::inst()->registerService($logger, LoggerInterface::class);

        (new UserDocsManifest())->regenerate([$this->fixturePath('no_content')], true);
    }

    public static function provideGetLocalisedDocDataWithModuleOverride(): array
    {
        // module_a only has English docs, module_b has English and French docs,
        // and module_d only has German docs
        return [
            'first module has priority' => [
                'locale' => 'en_US',
                'modules' => ['module_a', 'module_b'],
                'expectedModule' => 'test/module-a',
                'expectedLocale' => 'en',
            ],
            'second module has priority' => [
                'locale' => 'en_US',
                'modules' => ['module_b', 'module_a'],
                'expectedModule' => 'test/module-b',
                'expectedLocale' => 'en',
            ],
            'module with priority is used even if another module has a translation' => [
                'locale' => 'fr_FR',
                'modules' => ['module_a', 'module_b'],
                'expectedModule' => 'test/module-a',
                'expectedLocale' => 'en',
            ],
            'translation from module with priority' => [
                'locale' => 'fr_FR',
                'modules' => ['module_b', 'module_a'],
                'expectedModule' => 'test/module-b',
                'expectedLocale' => 'fr',
            ],
            'module with priority has no doc in the current locales' => [
                'locale' => 'en_US',
                'modules' => ['module_d', 'module_a'],
                'expectedModule' => 'test/module-a',
                'expectedLocale' => 'en',
            ],
        ];
    }

    #[DataProvider('provideGetLocalisedDocDataWithModuleOverride')]
    public function testGetLocalisedDocDataWithModuleOverride(
        string $locale,
        array $modules,
        string $expectedModule,
        string $expectedLocale
    ): void {
        i18n::set_locale($locale);

        $docData = $this->regenerateForModules($modules)->getLocalisedDocData();

        foreach (['section', 'section/page'] as $slug) {
            $this->assertSame($expectedModule, $docData[$slug]['module'], $slug);
            $this->assertSame($expectedLocale, $docData[$slug]['locale'], $slug);
        }
    }

    public function testGetLocalisedDocDataWithModuleOverrideRootWithoutIndex(): void
    {
        // module_c has priority but has no index.md for its root folder
        $docData = $this->regenerateForModules(['module_c', 'module_a'])->getLocalisedDocData();

        $this->assertSame('test/module-a', $docData['section']['module']);
        $this->assertTrue($docData['section']['isIndex']);
        $this->assertSame('test/module-c', $docData['section/page']['module']);
    }

    public function testGetDocDataWithModuleOverride(): void
    {
        // module_a has priority, but only module_b has French docs
        $manifest = $this->regenerateForModules(['module_a', 'module_b']);

        $this->assertSame('test/module-a', $manifest->getDocData('en')['section/page']['module']);
        $this->assertSame('test/module-b', $manifest->getDocData('fr')['section/page']['module']);
        $this->assertSame(['en', 'fr'], array_keys($manifest->getDocData()));
    }

    public function testGetDocDataWithExtension(): void
    {
        $docData = $this->regenerateWithExtensionModules(['two', 'one'])->getDocData();

        // Each locale only uses its own extensions
        $this->assertSame($this->extensionDocPath('one', '01_page.md'), $docData['en']['section/page']['filePath']);
        $this->assertSame('Extended page', $docData['en']['section/page']['title']);
        $this->assertSame(
            [$this->extensionDocPath('two', '01_page.md')],
            array_column($docData['en']['section/page']['extensions'], 'filePath')
        );
        $this->assertSame(
            $this->extensionDocPath('one', '01_page.md', 'fr'),
            $docData['fr']['section/page']['filePath']
        );
        $this->assertSame('Page étendue', $docData['fr']['section/page']['title']);
        $this->assertSame(
            [$this->extensionDocPath('two', '01_page.md', 'fr')],
            array_column($docData['fr']['section/page']['extensions'], 'filePath')
        );
        // An extension without an original isn't used as the page
        $this->assertArrayNotHasKey('section/extension_only', $docData['en']);
    }

    public function testGetDocDataWithModuleOverrideRootWithoutIndex(): void
    {
        // module_c has priority but has no index.md for its root folder
        $docData = $this->regenerateForModules(['module_c', 'module_a'])->getDocData('en');

        $this->assertSame('test/module-a', $docData['section']['module']);
        $this->assertSame('test/module-c', $docData['section/page']['module']);
    }

    public function testGetLocalisedTreeDataWithModuleOverride(): void
    {
        // module_b has priority, so its French title is used for the French locale
        i18n::set_locale('fr_FR');

        $tree = $this->regenerateForModules(['module_b', 'module_a'])->getLocalisedTreeData();

        $this->assertSame('Section B en français', $tree['section']['title']);
        $this->assertSame(['page'], array_keys($tree['section']['children']));
    }

    public function testInitWithDocumentationRoots(): void
    {
        $moduleManifest = new ModuleManifest(BASE_PATH);
        foreach (['module_a', 'module_b', 'module_c'] as $module) {
            $moduleManifest->addModule($this->fixturePath("module_override/$module"));
        }
        UserDocsManifest::config()->set('documentation_roots', [
            // module:path format
            'test/module-a:docs' => true,
            // excluded roots do not count toward the limit of one root for each module
            'test/module-a:other_docs' => false,
            // list item with a path relative to the project root
            FilesystemPath::makeRelative($this->fixturePath('module_override/module_b/docs'), BASE_PATH),
            // explicitly excluded
            'test/module-c:docs' => false,
        ]);

        ModuleLoader::inst()->pushManifest($moduleManifest);
        $manifest = new UserDocsManifest();
        try {
            $manifest->init(true);
        } finally {
            ModuleLoader::inst()->popManifest();
        }

        $this->assertSame(['test/module-a', 'test/module-b'], array_keys($this->getRawDocData($manifest)));
    }

    public function testInitWithMultipleRootsInModule(): void
    {
        UserDocsManifest::config()->set('documentation_roots', [
            'silverstripe/userdocs-admin:tests/php/fixtures/docs' => true,
            'silverstripe/userdocs-admin:tests/php/fixtures/docs_sibling' => true,
        ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            "Each module must only have one documentation root. Multiple roots found for 'silverstripe/userdocs-admin'"
        );

        (new UserDocsManifest())->init(true);
    }

    public function testInitWithRootOutsideModule(): void
    {
        // The manifest has no root module, so the docs fixture is not inside any module
        $moduleManifest = new ModuleManifest(BASE_PATH);
        $moduleManifest->addModule($this->fixturePath('module_override/module_a'));
        $docsPath = FilesystemPath::makeRelative($this->fixturePath('docs'), BASE_PATH);
        UserDocsManifest::config()->set('documentation_roots', [$docsPath]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Documentation root '$docsPath' must reside inside a module");

        ModuleLoader::inst()->pushManifest($moduleManifest);
        try {
            (new UserDocsManifest())->init(true);
        } finally {
            ModuleLoader::inst()->popManifest();
        }
    }

    public function testInitReusesCache(): void
    {
        $this->setDocumentationRoot('docs_sibling');
        (new UserDocsManifest())->init(true);

        // The cached manifest is used even though the documentation roots changed
        $this->setDocumentationRoot('docs');
        $manifest = new UserDocsManifest();
        $manifest->init(true);

        $state = $this->getRawDocData($manifest)[static::MODULE];
        $this->assertSame(['en'], array_keys($state));
        $this->assertSame(['sibling_section', 'sibling_section/page'], array_keys($state['en']));
    }

    public function testFlush(): void
    {
        $this->setDocumentationRoot('docs_sibling');
        (new UserDocsManifest())->init(true);

        UserDocsManifest::flush();
        $this->setDocumentationRoot('docs');
        $manifest = new UserDocsManifest();
        $manifest->init(true);

        $this->assertArrayHasKey('getting_started', $this->getRawDocData($manifest)[static::MODULE]['en']);
    }

    public function testInitWithInvalidCache(): void
    {
        Injector::inst()->get(CacheInterface::class . '.userdocsmanifest')->set('manifest', ['docData' => 'invalid']);

        $this->setDocumentationRoot('docs');
        $manifest = new UserDocsManifest();
        $manifest->init(true);

        $this->assertArrayHasKey('getting_started', $this->getRawDocData($manifest)[static::MODULE]['en']);
    }

    public function testRegenerateResetsManifest(): void
    {
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('docs')], true);

        // Regenerating fails part way through, so the old docs must not be left in the manifest
        try {
            $manifest->regenerate([$this->fixturePath('invalid')], true);
        } catch (InvalidArgumentException) {
        }

        $this->assertSame([], $this->getRawDocData($manifest));
    }

    public static function provideGetLocalisedDocDataInheritsFrontMatter(): array
    {
        $parentRecord = ParentRecord::class;
        $otherRecord = OtherRecord::class;
        return [
            'translation without the key uses the original' => [
                'slug' => 'section/missing_key',
                'expected' => ['title' => 'Clé manquante', 'classes' => $parentRecord, 'custom' => 'low'],
            ],
            'translation with an empty value keeps it' => [
                'slug' => 'section/empty_value',
                'expected' => ['classes' => []],
            ],
            'translation with different classes keeps them' => [
                'slug' => 'section/different_classes',
                'expected' => ['classes' => $otherRecord],
            ],
            'translation from another module uses the original' => [
                'slug' => 'section/cross_module',
                'expected' => ['title' => 'Autre module', 'classes' => $parentRecord],
            ],
        ];
    }

    #[DataProvider('provideGetLocalisedDocDataInheritsFrontMatter')]
    public function testGetLocalisedDocDataInheritsFrontMatter(string $slug, array $expected): void
    {
        i18n::set_locale('fr_FR');

        $docData = $this->regenerateForModules(['module_high', 'module_low'], 'frontmatter_inheritance')
            ->getLocalisedDocData();

        $this->assertSame('fr', $docData[$slug]['locale']);
        $this->assertSame($expected, $docData[$slug]['frontMatter']);
    }

    public function testGetLocalisedDocDataInheritsFrontMatterFromOverriddenDoc(): void
    {
        $docDatum = $this->regenerateForModules(['module_high', 'module_low'], 'frontmatter_inheritance')
            ->getLocalisedDocData()['section/override'];

        $this->assertSame('test/frontmatter-high', $docDatum['module']);
        // The title and "extends" only apply to the file they're in
        $this->assertSame(['classes' => ParentRecord::class], $docDatum['frontMatter']);
        $this->assertSame('Override', $docDatum['title']);
    }

    public function testGetLocalisedDocDataDoesNotInheritFrontMatterFromEarlierLocale(): void
    {
        i18n::set_locale('fr_FR');

        $docDatum = $this->regenerateForModules(['module_high', 'module_low'], 'frontmatter_inheritance')
            ->getLocalisedDocData()['section/override_of_translated'];

        // The English override replaces the English original, not the French translation
        $this->assertSame('test/frontmatter-high', $docDatum['module']);
        $this->assertSame(['classes' => ParentRecord::class], $docDatum['frontMatter']);
    }

    public static function provideGetDocClassesWithExtension(): array
    {
        return [
            'extension adds classes' => [
                'locale' => 'en_US',
            ],
            'translated extension without classes uses its original' => [
                'locale' => 'fr_FR',
            ],
        ];
    }

    #[DataProvider('provideGetDocClassesWithExtension')]
    public function testGetDocClassesWithExtension(string $locale): void
    {
        i18n::set_locale($locale);
        $manifest = $this->regenerateForModules(['module_high', 'module_low'], 'frontmatter_inheritance');

        $classes = $manifest->getDocClasses($manifest->getLocalisedDocData()['section/extended']);

        $this->assertSame(
            [
                strtolower(ParentRecord::class) => ParentRecord::class,
                strtolower(OtherRecord::class) => OtherRecord::class,
            ],
            $classes
        );
    }

    public static function provideGetAddedRelatedDocSlugs(): array
    {
        return [
            'paths in an index file are relative to its folder, or to the locale folder if they start with "/"' => [
                'slug' => 'main',
                'expected' => ['main/child', 'other/item', 'other', 'main/sub'],
            ],
            'one path as a string is relative to the folder of the file' => [
                'slug' => 'main/leaf',
                'expected' => ['main/sibling'],
            ],
            'numeric prefixes are removed from a path in a parent folder' => [
                'slug' => 'main/parent_path',
                'expected' => ['other/item'],
            ],
            'second number prefix in the folder name is kept' => [
                'slug' => '2024_reports/a',
                'expected' => ['2024_reports/b'],
            ],
            'entries are file paths, so percent signs are kept' => [
                'slug' => 'main/encoded',
                'expected' => ['main/my%20doc'],
            ],
            'anchors are dropped' => [
                'slug' => 'main/anchor',
                'expected' => ['main/sibling', 'main/other'],
            ],
            'docs that do not exist are included' => [
                'slug' => 'main/missing',
                'expected' => ['main/not_there'],
            ],
            'invalid entries are left out' => [
                'slug' => 'main/invalid',
                'expected' => ['main/valid'],
            ],
            'value that is not a string or a list' => [
                'slug' => 'main/scalar',
                'expected' => [],
            ],
            'a "~" at the start of a path is not the home directory' => [
                'slug' => 'main/tilde',
                'expected' => ['~drafts', '~notes'],
            ],
            'empty list' => [
                'slug' => 'main/empty',
                'expected' => [],
            ],
            'key is not set' => [
                'slug' => 'main/none',
                'expected' => [],
            ],
        ];
    }

    #[DataProvider('provideGetAddedRelatedDocSlugs')]
    public function testGetAddedRelatedDocSlugs(string $slug, array $expected): void
    {
        $warnings = $this->captureWarnings();
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('add_related_docs')], true);
        $warnings->exchangeArray([]);

        $slugs = $manifest->getAddedRelatedDocSlugs($manifest->getLocalisedDocData()[$slug]);

        $this->assertSame($expected, $slugs);
        // Warnings are only logged when the manifest is generated
        $this->assertEmpty($warnings->getArrayCopy());
    }

    public function testGetAddedRelatedDocSlugsWithExtensions(): void
    {
        $manifest = $this->regenerateForModules(['module_page', 'module_extension'], 'add_related_docs_extensions');

        $slugs = $manifest->getAddedRelatedDocSlugs($manifest->getLocalisedDocData()['section/page']);

        // The extension adds its entries after the ones of the doc. Duplicates are removed when the list is rendered.
        $this->assertSame(['section/own', 'section/extra', 'section/own'], $slugs);
    }

    public function testRegenerateWarnsAboutAddedRelatedDocs(): void
    {
        $warnings = $this->captureWarnings();
        $manifest = new UserDocsManifest();

        $manifest->regenerate([$this->fixturePath('add_related_docs')], true);

        $mainPath = $this->fixturePath('add_related_docs/en/01_main');
        $invalid = 'an invalid "add_related_docs"';
        $notDoc = 'It is not a link to a doc.';
        $outside = 'It is outside the documentation root.';
        $withAnchor = 'with an anchor. The anchor is ignored.';
        $expected = [
            "Documentation at $mainPath/04_anchor.md has an \"add_related_docs\" entry \"sibling.md#details\""
                . " $withAnchor",
            "Documentation at $mainPath/04_anchor.md has an \"add_related_docs\" entry \"other.md#\" $withAnchor",
            "Documentation at $mainPath/06_invalid.md has $invalid entry \"sibling.txt\". $notDoc",
            "Documentation at $mainPath/06_invalid.md has $invalid entry \"https://example.com/a.md\". $notDoc",
            "Documentation at $mainPath/06_invalid.md has $invalid entry \"//example.com/a.md\". $notDoc",
            "Documentation at $mainPath/06_invalid.md has $invalid entry \"sibling.md?x=1\". $notDoc",
            "Documentation at $mainPath/06_invalid.md has $invalid entry. It is not a string.",
            "Documentation at $mainPath/06_invalid.md has $invalid entry. It is not a string.",
            "Documentation at $mainPath/06_invalid.md has $invalid entry \"../../../x.md\". $outside",
            "Documentation at $mainPath/06_invalid.md has $invalid entry \"/../x.md\". $outside",
            "Documentation at $mainPath/07_scalar.md has $invalid value. It must be a string or a list of strings.",
            "Documentation at $mainPath/11_root_path.md has $invalid entry \"../../index.md\". $outside",
        ];
        // Valid paths to docs that don't exist, empty lists and docs without the key have no warning
        $this->assertEqualsCanonicalizing($expected, $warnings->getArrayCopy());
    }

    public function testRegenerateWarnsAboutAddedRelatedDocsInExtensions(): void
    {
        $warnings = $this->captureWarnings();

        $this->regenerateForModules(['module_page', 'module_extension'], 'add_related_docs_extensions');

        $extensionPath = $this->fixturePath('add_related_docs_extensions/module_extension')
            . '/docs/en/01_section/01_page.md';
        $expected = "Documentation at $extensionPath has an invalid \"add_related_docs\" entry \"page.txt\"."
            . ' It is not a link to a doc.';
        $this->assertSame([$expected], $warnings->getArrayCopy());
    }

    public function testGetLocalisedClassMap(): void
    {
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('class_map')], true);

        $classMap = $manifest->getLocalisedClassMap();

        ksort($classMap);
        $this->assertSame(
            [
                strtolower(BaseRecord::class) => ['records'],
                // Docs are in the order of the navigation tree, so docs in a folder come before the next doc.
                // The class name in the frontmatter of "records/child" has a different case and a leading backslash.
                strtolower(ChildRecord::class) => ['records/folder/deep', 'records/child'],
                // The doc without content isn't included
                strtolower(OtherRecord::class) => ['records/parent'],
                // The doc that is primary for the class comes first
                strtolower(ParentRecord::class) => ['records/primary', 'records/parent'],
            ],
            $classMap
        );
    }

    public function testGetLocalisedClassMapFromCache(): void
    {
        $builtManifest = new UserDocsManifest();
        $builtManifest->regenerate([$this->fixturePath('class_map')], true);
        $expected = $builtManifest->getLocalisedClassMap();
        // The new manifest has no documentation roots, so it can only get the class map from the cache
        UserDocsManifest::config()->set('documentation_roots', []);

        $classMap = (new UserDocsManifest())->getLocalisedClassMap();

        $this->assertNotEmpty($expected);
        $this->assertSame($expected, $classMap);
    }

    public function testGetLocalisedClassMapWithoutCacheOrInit(): void
    {
        $this->setDocumentationRoot('class_map');

        $classMap = (new TestUserDocsManifest())->getLocalisedClassMap();

        $this->assertSame(['records'], $classMap[strtolower(BaseRecord::class)]);
    }

    public function testGetLocalisedClassMapAfterRegenerate(): void
    {
        $manifest = new UserDocsManifest();
        $manifest->regenerate([$this->fixturePath('class_map')], true);
        $manifest->getLocalisedClassMap();

        $manifest->regenerate([$this->fixturePath('related_docs')], true);

        // The class map from the old docs isn't used, by this manifest or by others that read the cache
        UserDocsManifest::config()->set('documentation_roots', []);
        $expectedSlugs = [
            'pages/specific',
            'pages/specific/also_child',
            'pages/specific/deeper/grand',
            'tools/child_tool',
            'tools/off',
        ];
        $this->assertSame($expectedSlugs, $manifest->getLocalisedClassMap()[strtolower(ChildRecord::class)]);
        $this->assertSame(
            $expectedSlugs,
            (new UserDocsManifest())->getLocalisedClassMap()[strtolower(ChildRecord::class)]
        );
    }

    public function testGetLocalisedClassMapFromOlderManifest(): void
    {
        $olderManifest = new UserDocsManifest();
        $olderManifest->regenerate([$this->fixturePath('class_map')], true);
        $newerManifest = new UserDocsManifest();
        $newerManifest->regenerate([$this->fixturePath('related_docs')], true);

        $olderClassMap = $olderManifest->getLocalisedClassMap();
        $newerClassMap = $newerManifest->getLocalisedClassMap();

        // The class map that the older manifest builds isn't cached as the class map of the newer manifest
        $this->assertSame(['records'], $olderClassMap[strtolower(BaseRecord::class)]);
        $this->assertSame(['pages'], $newerClassMap[strtolower(BaseRecord::class)]);
    }

    public function testGetLocalisedClassMapAfterGenerationIDIsRemovedFromCache(): void
    {
        $this->setDocumentationRoot('class_map');
        $expected = (new TestUserDocsManifest())->getLocalisedClassMap();
        $cache = Injector::inst()->get(CacheInterface::class . '.userdocsmanifest');
        $cache->delete('classMapGenerationID');

        (new TestUserDocsManifest())->getLocalisedClassMap();

        // The ID of the cached manifest is used again, so the cached class map can be read without the manifest
        UserDocsManifest::config()->set('documentation_roots', []);
        $this->assertSame($expected, (new UserDocsManifest())->getLocalisedClassMap());
    }

    public function testGetLocalisedClassMapForEachLocale(): void
    {
        $manifest = $this->regenerateForModules(['module_high', 'module_low'], 'frontmatter_inheritance');

        $englishClassMap = $manifest->getLocalisedClassMap();
        i18n::set_locale('fr_FR');
        $frenchClassMap = $manifest->getLocalisedClassMap();

        // The French translation names a different class
        $this->assertContains('section/different_classes', $englishClassMap[strtolower(ParentRecord::class)]);
        $this->assertNotContains('section/different_classes', $englishClassMap[strtolower(OtherRecord::class)]);
        $this->assertContains('section/different_classes', $frenchClassMap[strtolower(OtherRecord::class)]);
        $this->assertNotContains('section/different_classes', $frenchClassMap[strtolower(ParentRecord::class)]);
    }

    /**
     * Get the doc data the manifest stores, keyed by module, then locale, then slug.
     */
    private function getRawDocData(UserDocsManifest $manifest): array
    {
        return (new ReflectionProperty(UserDocsManifest::class, 'docData'))->getValue($manifest);
    }

    public function testGetRootPathInModule(): void
    {
        $this->assertSame('tests/php/fixtures/docs', $this->getDocsManifest()->getRootPathInModule(static::MODULE));
    }

    public function testGetRootPathInModuleWithoutDocs(): void
    {
        $this->assertNull($this->getDocsManifest()->getRootPathInModule('silverstripe/framework'));
    }

    private function getDocsManifest(): UserDocsManifest
    {
        if (!static::$docsManifest) {
            static::$docsManifest = new UserDocsManifest();
            static::$docsManifest->regenerate([$this->fixturePath('docs')], true);
        }
        return static::$docsManifest;
    }

    private function getLocalisationManifest(): UserDocsManifest
    {
        if (!static::$localisationManifest) {
            static::$localisationManifest = new UserDocsManifest();
            static::$localisationManifest->regenerate([$this->fixturePath('localisation')], true);
        }
        return static::$localisationManifest;
    }

    /**
     * Build a manifest from the docs of the given fixture modules.
     *
     * @param string[] $modules Module directory names, from highest to lowest priority
     * @param string $fixture The fixture folder that has the module directories
     */
    private function regenerateForModules(array $modules, string $fixture = 'module_override'): UserDocsManifest
    {
        $moduleManifest = new ModuleManifest(BASE_PATH);
        $docRoots = [];
        foreach ($modules as $module) {
            $modulePath = $this->fixturePath("$fixture/$module");
            $moduleManifest->addModule($modulePath);
            $docRoots[] = Path::join($modulePath, 'docs');
        }
        ModuleLoader::inst()->pushManifest($moduleManifest);
        $manifest = new UserDocsManifest();
        try {
            $manifest->regenerate($docRoots, true);
        } finally {
            ModuleLoader::inst()->popManifest();
        }
        return $manifest;
    }

    private function setDocumentationRoot(string $fixture): void
    {
        UserDocsManifest::config()->set('documentation_roots', [
            "silverstripe/userdocs-admin:tests/php/fixtures/$fixture" => true,
        ]);
    }

    /**
     * Build a manifest from the docs in the fixture modules, in priority order (highest first)
     */
    private function regenerateWithExtensionModules(array $moduleNames): UserDocsManifest
    {
        $this->pushExtensionModules($moduleNames);
        $manifest = UserDocsManifest::create();
        $manifest->regenerate(
            array_map(fn (string $moduleName) => $this->getExtensionModulePath($moduleName) . '/docs', $moduleNames),
            true
        );
        return $manifest;
    }

    private function extensionDocPath(string $moduleName, string $fileName, string $locale = 'en'): string
    {
        return $this->getExtensionModulePath($moduleName) . "/docs/$locale/01_section/$fileName";
    }

    /**
     * Register a logger that adds each warning to the returned list
     */
    private function captureWarnings(): ArrayObject
    {
        $warnings = new ArrayObject();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message) use ($warnings) {
            $warnings->append($message);
        });
        Injector::inst()->registerService($logger, LoggerInterface::class);
        return $warnings;
    }

    private function fixturePath(string $path): string
    {
        return Path::join(dirname(__DIR__), 'fixtures', $path);
    }
}
