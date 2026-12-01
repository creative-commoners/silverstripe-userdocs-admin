<?php

namespace SilverStripe\UserDocs\Forms;

use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\Form;
use SilverStripe\ORM\DataObject;
use SilverStripe\UserDocs\Admin\UserDocsAdmin;
use SilverStripe\UserDocs\Admin\UserDocsClassResolver;

/**
 * Tells the in-context docs button which doc to open for a CMS form that edits a record.
 * The slug of the main doc for the class of the record is added to the form as the "data-userdocs-slug" attribute.
 *
 * @extends Extension<Form>
 */
class UserDocsFormExtension extends Extension
{
    protected function onBeforeRender(Form $form): void
    {
        $slug = $this->getDocSlug($form);
        if ($slug !== null) {
            $form->setAttribute('data-userdocs-slug', $slug);
        }
    }

    /**
     * Get the slug of the doc for the record that the form edits.
     * Returns null if the form isn't a CMS form that edits a record, or if there is no doc for the record.
     */
    private function getDocSlug(Form $form): ?string
    {
        // The CMS marks forms that edit a record with this class
        if (!$form->hasExtraClass('cms-edit-form')) {
            return null;
        }
        // The user docs section doesn't need a button to open its own docs
        $controller = Controller::curr();
        if (!($controller instanceof LeftAndMain) || $controller instanceof UserDocsAdmin) {
            return null;
        }
        // Forms for other data, such as an ArrayData record, have no docs
        $record = $form->getRecord();
        if (!($record instanceof DataObject)) {
            return null;
        }
        // The panel gets the doc from the user docs section, so the user must be able to view that section
        if (!UserDocsAdmin::singleton()->canView()) {
            return null;
        }
        return UserDocsClassResolver::singleton()->getSlugForClass(get_class($record));
    }
}
