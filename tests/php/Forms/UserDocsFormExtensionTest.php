<?php

namespace SilverStripe\UserDocs\Tests\Forms;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Admin\SecurityAdmin;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Model\ArrayData;
use SilverStripe\Security\Group;
use SilverStripe\UserDocs\Admin\UserDocsAdmin;
use SilverStripe\UserDocs\Admin\UserDocsClassResolver;
use SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest\StubUserDocsClassResolver;
use SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest\TestController;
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

    public static function provideOnBeforeRender(): array
    {
        return [
            'form in a CMS section' => [
                'controllerClass' => SecurityAdmin::class,
            ],
            'form in the user docs section' => [
                'controllerClass' => UserDocsAdmin::class,
            ],
        ];
    }

    #[DataProvider('provideOnBeforeRender')]
    public function testOnBeforeRender(string $controllerClass): void
    {
        // The form is an edit form because of its class, whatever its name is
        $form = $this->renderForm($controllerClass, TestRecord::create(), true, 'CustomEditForm');

        $this->assertSame('records/test_record', $form->getAttribute('data-userdocs-slug'));
    }

    public static function provideOnBeforeRenderWithoutButton(): array
    {
        return [
            'record without docs' => [
                'controllerClass' => SecurityAdmin::class,
                'recordClass' => Group::class,
                'isEditForm' => true,
            ],
            'record that is not a DataObject' => [
                'controllerClass' => SecurityAdmin::class,
                'recordClass' => ArrayData::class,
                'isEditForm' => true,
            ],
            'form that is not an edit form' => [
                'controllerClass' => SecurityAdmin::class,
                'recordClass' => TestRecord::class,
                'isEditForm' => false,
            ],
            'form outside the CMS' => [
                'controllerClass' => TestController::class,
                'recordClass' => TestRecord::class,
                'isEditForm' => true,
            ],
            'form without a record' => [
                'controllerClass' => SecurityAdmin::class,
                'recordClass' => null,
                'isEditForm' => true,
            ],
        ];
    }

    #[DataProvider('provideOnBeforeRenderWithoutButton')]
    public function testOnBeforeRenderWithoutButton(
        string $controllerClass,
        ?string $recordClass,
        bool $isEditForm
    ): void {
        $record = $recordClass ? $recordClass::create() : null;

        $form = $this->renderForm($controllerClass, $record, $isEditForm);

        $this->assertNull($form->getAttribute('data-userdocs-slug'));
    }

    public function testOnBeforeRenderWithoutUserDocsAccess(): void
    {
        $this->logInWithPermission('SOME_OTHER_PERMISSION');

        $form = $this->renderForm(SecurityAdmin::class, TestRecord::create(), true);

        $this->assertNull($form->getAttribute('data-userdocs-slug'));
    }

    /**
     * Render a form while the given controller is the current controller.
     *
     * @param bool $isEditForm Whether the form has the class that the CMS gives to forms that edit a record
     */
    private function renderForm(
        string $controllerClass,
        ?object $record,
        bool $isEditForm,
        string $formName = 'EditForm'
    ): Form {
        $request = new HTTPRequest('GET', '/');
        $request->setSession(new Session([]));
        /** @var Controller $controller */
        $controller = $controllerClass::create();
        $controller->setRequest($request);
        $controller->pushCurrent();
        try {
            $form = Form::create($controller, $formName, FieldList::create(), FieldList::create());
            if ($isEditForm) {
                $form->addExtraClass('cms-edit-form');
            }
            if ($record) {
                $form->loadDataFrom($record);
            }
            $form->forTemplate();
        } finally {
            $controller->popCurrent();
        }
        return $form;
    }
}
