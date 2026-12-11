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
 * The slug of the doc is added to the form as the "data-userdocs-slug" attribute.
 * The doc is the main doc for the class of the record, or for a class in "controller_doc_classes".
 * React forms and server-rendered forms both get their attributes from the form, so both get the attribute.
 *
 * @extends Extension<Form>
 */
class UserDocsFormExtension extends Extension
{
    /**
     * Maps the class of a controller to another class.
     * Forms built by that controller use the main doc for the other class, not the doc for the record.
     * The class of the controller must match exactly. Subclasses are not included.
     * A doc must name the other class itself. Its parent classes are not checked.
     * If no doc names it, the doc for the record is used.
     */
    private static array $controller_doc_classes = [];

    /**
     * Add the slug of the doc for the form to the attributes of the form.
     */
    protected function updateAttributes(array &$attributes): void
    {
        $slug = $this->getDocSlug();
        if ($slug !== null) {
            $attributes['data-userdocs-slug'] = $slug;
        }
    }

    /**
     * Get the slug of the doc for the form.
     * Returns null if the current controller isn't an admin controller, if the form has no DataObject record,
     * or if there is no doc.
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
        return $this->getControllerDocSlug()
            ?? UserDocsClassResolver::singleton()->getSlugForClass(get_class($record));
    }

    /**
     * Get the slug of the main doc for the class that "controller_doc_classes" maps the controller of the form to.
     * The form's controller is the controller that built the form. It can be different from the current controller.
     * Returns null if the controller isn't mapped, or if no doc names the mapped class.
     */
    private function getControllerDocSlug(): ?string
    {
        $controller = $this->getOwner()->getController();
        if ($controller === null) {
            return null;
        }
        $docClass = $this->getOwner()->config()->get('controller_doc_classes')[get_class($controller)] ?? null;
        if ($docClass === null) {
            return null;
        }
        return UserDocsClassResolver::singleton()->getSlugsForClass($docClass)[0] ?? null;
    }
}
