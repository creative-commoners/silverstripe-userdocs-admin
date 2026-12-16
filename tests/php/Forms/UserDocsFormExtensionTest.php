<?php

namespace SilverStripe\UserDocs\Tests\Forms;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Admin\SecurityAdmin;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Model\ArrayData;
use SilverStripe\Security\Group;
use SilverStripe\UserDocs\Admin\UserDocsAdmin;
use SilverStripe\UserDocs\Admin\UserDocsClassResolver;
use SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest\StubUserDocsClassResolver;
use SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest\TestAdminController;
use SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest\TestController;
use SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest\TestDocClass;
use SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest\TestDocSubClass;
use SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest\TestMappedController;
use SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest\TestMappedSubController;
use SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest\TestRecord;

class UserDocsFormExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        TestRecord::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Injector::inst()->registerService(
            new StubUserDocsClassResolver([TestRecord::class => 'records/test_record']),
            UserDocsClassResolver::class
        );
        $this->logInWithPermission('ADMIN');
    }

    public static function provideUpdateAttributes(): array
    {
        return [
            'form in a CMS section' => [
                'controllerClass' => SecurityAdmin::class,
                'extraClass' => 'cms-edit-form',
            ],
            'form in the user docs section' => [
                'controllerClass' => UserDocsAdmin::class,
                'extraClass' => 'cms-edit-form',
            ],
            'form without the edit form class' => [
                'controllerClass' => SecurityAdmin::class,
                'extraClass' => null,
            ],
            'form in an admin controller that is not a LeftAndMain' => [
                'controllerClass' => TestAdminController::class,
                'extraClass' => null,
            ],
        ];
    }

    #[DataProvider('provideUpdateAttributes')]
    public function testUpdateAttributes(string $controllerClass, ?string $extraClass): void
    {
        $attributes = $this->getFormAttributes($controllerClass, TestRecord::create(), $extraClass);

        $this->assertSame('records/test_record', $attributes['data-userdocs-slug']);
    }

    public static function provideUpdateAttributesWithoutSlug(): array
    {
        return [
            'record without docs' => [
                'controllerClass' => SecurityAdmin::class,
                'recordClass' => Group::class,
            ],
            'record that is not a DataObject' => [
                'controllerClass' => SecurityAdmin::class,
                'recordClass' => ArrayData::class,
            ],
            'form outside the CMS' => [
                'controllerClass' => TestController::class,
                'recordClass' => TestRecord::class,
            ],
            'form without a record' => [
                'controllerClass' => SecurityAdmin::class,
                'recordClass' => null,
            ],
        ];
    }

    #[DataProvider('provideUpdateAttributesWithoutSlug')]
    public function testUpdateAttributesWithoutSlug(string $controllerClass, ?string $recordClass): void
    {
        $record = $recordClass ? $recordClass::create() : null;

        $attributes = $this->getFormAttributes($controllerClass, $record);

        $this->assertArrayNotHasKey('data-userdocs-slug', $attributes);
    }

    public function testUpdateAttributesWithoutUserDocsAccess(): void
    {
        $this->logInWithPermission('SOME_OTHER_PERMISSION');

        $attributes = $this->getFormAttributes(SecurityAdmin::class, TestRecord::create());

        $this->assertArrayNotHasKey('data-userdocs-slug', $attributes);
    }

    public static function provideUpdateAttributesWithControllerDocClass(): array
    {
        return [
            'mapped controller with a doc for the mapped class' => [
                'currentControllerClass' => TestMappedController::class,
                'formControllerClass' => TestMappedController::class,
                'docClass' => TestDocClass::class,
                'expectedSlug' => 'docs/test_doc_class',
            ],
            'mapped class has no doc' => [
                'currentControllerClass' => TestMappedController::class,
                'formControllerClass' => TestMappedController::class,
                'docClass' => TestDocSubClass::class,
                'expectedSlug' => 'records/test_record',
            ],
            'subclass of a mapped controller' => [
                'currentControllerClass' => TestMappedSubController::class,
                'formControllerClass' => TestMappedSubController::class,
                'docClass' => TestDocClass::class,
                'expectedSlug' => 'records/test_record',
            ],
            'form built by a mapped controller in another current controller' => [
                'currentControllerClass' => TestAdminController::class,
                'formControllerClass' => TestMappedController::class,
                'docClass' => TestDocClass::class,
                'expectedSlug' => 'docs/test_doc_class',
            ],
            'form built by another controller in a mapped current controller' => [
                'currentControllerClass' => TestMappedController::class,
                'formControllerClass' => TestAdminController::class,
                'docClass' => TestDocClass::class,
                'expectedSlug' => 'records/test_record',
            ],
        ];
    }

    #[DataProvider('provideUpdateAttributesWithControllerDocClass')]
    public function testUpdateAttributesWithControllerDocClass(
        string $currentControllerClass,
        string $formControllerClass,
        string $docClass,
        string $expectedSlug
    ): void {
        // Docs name TestDocClass but not its subclass TestDocSubClass
        Injector::inst()->registerService(
            new StubUserDocsClassResolver([
                TestRecord::class => 'records/test_record',
                TestDocClass::class => 'docs/test_doc_class',
            ]),
            UserDocsClassResolver::class
        );
        Config::modify()->set(
            Form::class,
            'controller_doc_classes',
            [TestMappedController::class => $docClass]
        );

        $attributes = $this->getFormAttributes(
            $currentControllerClass,
            TestRecord::create(),
            formControllerClass: $formControllerClass
        );

        $this->assertSame($expectedSlug, $attributes['data-userdocs-slug']);
    }

    /**
     * Get the attributes of a form while the given controller is the current controller.
     * The form is built by the current controller, or by a new controller of $formControllerClass if it is given.
     */
    private function getFormAttributes(
        string $controllerClass,
        ?object $record,
        ?string $extraClass = null,
        ?string $formControllerClass = null
    ): array {
        $request = new HTTPRequest('GET', '/');
        $request->setSession(new Session([]));
        /** @var Controller $controller */
        $controller = $controllerClass::create();
        $controller->setRequest($request);
        $controller->pushCurrent();
        try {
            $formController = $formControllerClass ? $formControllerClass::create() : $controller;
            $form = Form::create($formController, 'EditForm', FieldList::create(), FieldList::create());
            if ($extraClass) {
                $form->addExtraClass($extraClass);
            }
            if ($record) {
                $form->loadDataFrom($record);
            }
            $attributes = $form->getAttributes();
        } finally {
            $controller->popCurrent();
        }
        return $attributes;
    }
}
