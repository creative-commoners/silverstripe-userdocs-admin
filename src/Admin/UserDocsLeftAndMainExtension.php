<?php

namespace SilverStripe\UserDocs\Admin;

use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Control\Director;
use SilverStripe\Core\Extension;

/**
 * Tells the in-context docs button which doc to open for admin screens that have no record.
 * The client config of each admin section gets the slug of the main doc for each URL of the section that lists records.
 *
 * @extends Extension<LeftAndMain>
 */
class UserDocsLeftAndMainExtension extends Extension
{
    protected function updateClientConfig(array &$clientConfig): void
    {
        $slugs = $this->getDocSlugs();
        if (!empty($slugs)) {
            $clientConfig['userDocsSlugs'] = $slugs;
        }
    }

    /**
     * Get the slug of the main doc for each URL of the section, keyed by the URL relative to the base URL.
     *
     * @return array<string, string>
     */
    private function getDocSlugs(): array
    {
        $admin = $this->getOwner();
        // LeftAndMain itself isn't a section
        if (get_class($admin) === LeftAndMain::class) {
            return [];
        }
        // The panel gets the doc from the user docs section, so the user must be able to view that section
        if (!UserDocsAdmin::singleton()->canView()) {
            return [];
        }
        $resolver = UserDocsClassResolver::singleton();
        $slugs = [];
        foreach ($this->getModelClassesByLink() as $link => $modelClass) {
            $slug = $resolver->getSlugForAdmin(get_class($admin), $modelClass);
            if ($slug !== null) {
                $slugs[trim(Director::makeRelative($link), '/')] = $slug;
            }
        }
        return $slugs;
    }

    /**
     * Get the model class for each link of the section that lists records.
     *
     * @return array<string, string|null>
     */
    private function getModelClassesByLink(): array
    {
        $admin = $this->getOwner();
        if (!($admin instanceof ModelAdmin)) {
            $modelClass = $admin->getModelClass();
            return [$admin->Link() => $modelClass === '' ? null : $modelClass];
        }
        $modelClasses = [];
        foreach ($admin->getManagedModels() as $modelTab => $options) {
            // ModelAdmin uses the tab as the model class when the tab has no dataClass
            $modelClass = $options['dataClass'] ?? $modelTab;
            // The section opens at the first tab when the URL has no tab
            if (empty($modelClasses)) {
                $modelClasses[$admin->Link()] = $modelClass;
            }
            $modelClasses[$admin->getLinkForModelTab($modelTab)] = $modelClass;
        }
        return $modelClasses;
    }
}
