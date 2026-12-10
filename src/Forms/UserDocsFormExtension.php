<?php

namespace SilverStripe\UserDocs\Forms;

use SilverStripe\Admin\AdminController;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\Form;
use SilverStripe\ORM\DataObject;
use SilverStripe\UserDocs\Admin\UserDocsAdmin;
use SilverStripe\UserDocs\Admin\UserDocsClassResolver;

/**
 * Tells the in-context docs button which doc to open for a form in the CMS that has a record.
 * The slug of the main doc for the class of the record is added to the form as the "data-userdocs-slug" attribute.
 * React forms and server-rendered forms both get their attributes from the form, so both get the attribute.
 *
 * @extends Extension<Form>
 */
class UserDocsFormExtension extends Extension
{
    /**
     * Add the slug of the doc for the record of the form to the attributes of the form.
     */
    protected function updateAttributes(array &$attributes): void
    {
        $slug = $this->getDocSlug();
        if ($slug !== null) {
            $attributes['data-userdocs-slug'] = $slug;
        }
    }

    /**
     * Get the slug of the doc for the record of the form.
     * Returns null if the current controller isn't an admin controller, if the form has no DataObject record,
     * or if there is no doc for the record.
     */
    private function getDocSlug(): ?string
    {
        // Only forms in the CMS get a button
        if (!(Controller::curr() instanceof AdminController)) {
            return null;
        }
        // Forms for other data, such as an ArrayData record, have no docs
        $record = $this->getOwner()->getRecord();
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
