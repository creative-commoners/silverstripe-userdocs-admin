<?php

namespace SilverStripe\UserDocs\Tests\Admin\UserDocsLeftAndMainExtensionTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\UserDocs\Admin\UserDocsClassResolver;

/**
 * A resolver with fixed slugs for admin classes and for record classes, so no docs need to be read.
 */
class StubUserDocsClassResolver extends UserDocsClassResolver implements TestOnly
{
    private array $slugs;

    private array $classSlugs;

    /**
     * @param array $slugs Slugs keyed by admin class, then by model class. An empty string is used for no model class.
     * @param array $classSlugs Slugs keyed by record class
     */
    public function __construct(array $slugs, array $classSlugs = [])
    {
        $this->slugs = $slugs;
        $this->classSlugs = $classSlugs;
    }

    public function getSlugForAdmin(string $adminClass, ?string $modelClass): ?string
    {
        return $this->slugs[$adminClass][$modelClass ?? ''] ?? null;
    }

    public function getSlugForClass(string $class): ?string
    {
        return $this->classSlugs[$class] ?? null;
    }
}
