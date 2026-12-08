<?php

namespace SilverStripe\UserDocs\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\UserDocs\Admin\UserDocsAdmin;
use SilverStripe\UserDocs\Admin\UserDocsClassResolver;
use SilverStripe\UserDocs\Tests\Admin\UserDocsLeftAndMainExtensionTest\StubUserDocsClassResolver;
use SilverStripe\UserDocs\Tests\Admin\UserDocsLeftAndMainExtensionTest\TestAdmin;
use SilverStripe\UserDocs\Tests\Admin\UserDocsLeftAndMainExtensionTest\TestModelAdmin;
use SilverStripe\UserDocs\Tests\DocClasses\ChildRecord;
use SilverStripe\UserDocs\Tests\DocClasses\ParentRecord;

class UserDocsLeftAndMainExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    public function testUpdateClientConfig(): void
    {
        $this->useSlugs([TestAdmin::class => [ChildRecord::class => 'admin/doc']]);
        $this->logInWithPermission('ADMIN');

        $clientConfig = TestAdmin::singleton()->getClientConfig();

        $this->assertSame(['admin/userdocs-test-admin' => 'admin/doc'], $clientConfig['userDocsSlugs']);
    }

    public function testUpdateClientConfigRecordSlug(): void
    {
        $this->useSlugs([], [ChildRecord::class => 'record/doc']);
        $this->logInWithPermission('ADMIN');

        $clientConfig = TestAdmin::singleton()->getClientConfig();

        $this->assertSame('record/doc', $clientConfig['userDocsRecordSlug']);
    }

    public function testUpdateClientConfigRecordSlugWithoutRecordDocs(): void
    {
        $this->useSlugs([], [ParentRecord::class => 'record/doc']);
        $this->logInWithPermission('ADMIN');

        $clientConfig = TestAdmin::singleton()->getClientConfig();

        $this->assertArrayNotHasKey('userDocsRecordSlug', $clientConfig);
    }

    public function testUpdateClientConfigRecordSlugWithoutModelClass(): void
    {
        TestAdmin::config()->set('model_class', '');
        $this->useSlugs([], ['' => 'record/doc']);
        $this->logInWithPermission('ADMIN');

        $clientConfig = TestAdmin::singleton()->getClientConfig();

        $this->assertArrayNotHasKey('userDocsRecordSlug', $clientConfig);
    }

    public function testUpdateClientConfigForUserDocsSection(): void
    {
        $this->useSlugs([UserDocsAdmin::class => ['' => 'cms/basics']]);
        $this->logInWithPermission('ADMIN');

        $clientConfig = UserDocsAdmin::singleton()->getClientConfig();

        $this->assertSame(['admin/user-docs' => 'cms/basics'], $clientConfig['userDocsSlugs']);
    }

    public function testUpdateClientConfigWithoutModelClass(): void
    {
        TestAdmin::config()->set('model_class', '');
        $this->useSlugs([TestAdmin::class => ['' => 'admin/doc']]);
        $this->logInWithPermission('ADMIN');

        $clientConfig = TestAdmin::singleton()->getClientConfig();

        $this->assertSame(['admin/userdocs-test-admin' => 'admin/doc'], $clientConfig['userDocsSlugs']);
    }

    public function testUpdateClientConfigForModelAdmin(): void
    {
        $this->useSlugs([
            TestModelAdmin::class => [
                ChildRecord::class => 'child/doc',
                ParentRecord::class => 'parent/doc',
            ],
        ]);
        $this->logInWithPermission('ADMIN');

        $clientConfig = TestModelAdmin::singleton()->getClientConfig();

        // The URL without a tab opens the first tab. Tabs without docs are left out.
        $expected = [
            'admin/userdocs-test-model-admin' => 'child/doc',
            'admin/userdocs-test-model-admin/first-tab' => 'child/doc',
            'admin/userdocs-test-model-admin/SilverStripe-UserDocs-Tests-DocClasses-ParentRecord' => 'parent/doc',
        ];
        $this->assertSame($expected, $clientConfig['userDocsSlugs']);
    }

    public static function provideUpdateClientConfigWithoutSlugs(): array
    {
        return [
            'user cannot view the user docs section' => [
                'adminClass' => TestAdmin::class,
                'permission' => 'SOME_OTHER_PERMISSION',
                'hasDocs' => true,
            ],
            'LeftAndMain itself' => [
                'adminClass' => LeftAndMain::class,
                'permission' => 'ADMIN',
                'hasDocs' => true,
            ],
            'section without docs' => [
                'adminClass' => TestAdmin::class,
                'permission' => 'ADMIN',
                'hasDocs' => false,
            ],
        ];
    }

    #[DataProvider('provideUpdateClientConfigWithoutSlugs')]
    public function testUpdateClientConfigWithoutSlugs(string $adminClass, string $permission, bool $hasDocs): void
    {
        $admin = Injector::inst()->get($adminClass);
        $slugs = [];
        $classSlugs = [];
        if ($hasDocs) {
            $slugs[$adminClass][$admin->getModelClass()] = 'admin/doc';
            $classSlugs[$admin->getModelClass()] = 'record/doc';
        }
        $this->useSlugs($slugs, $classSlugs);
        $this->logInWithPermission($permission);

        $clientConfig = $admin->getClientConfig();
        $this->assertArrayNotHasKey('userDocsSlugs', $clientConfig);
        $this->assertArrayNotHasKey('userDocsRecordSlug', $clientConfig);
    }

    /**
     * Use a resolver with the given slugs.
     *
     * @param array $slugs Slugs keyed by admin class, then by model class
     * @param array $classSlugs Slugs keyed by record class
     */
    private function useSlugs(array $slugs, array $classSlugs = []): void
    {
        Injector::inst()->registerService(
            new StubUserDocsClassResolver($slugs, $classSlugs),
            UserDocsClassResolver::class
        );
    }
}
