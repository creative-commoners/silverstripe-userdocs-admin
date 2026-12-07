<?php

namespace SilverStripe\UserDocs\Tests\Admin\UserDocsLeftAndMainExtensionTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\UserDocs\Admin\UserDocsClassResolver;

/**
 * A resolver with a fixed slug for each admin class and model class, so no docs need to be read.
 */
class StubUserDocsClassResolver extends UserDocsClassResolver implements TestOnly
{
    private array $slugs;

    /**
     * @param array $slugs Slugs keyed by admin class, then by model class. An empty string is used for no model class.
     */
    public function __construct(array $slugs)
    {
        $this->slugs = $slugs;
    }

    public function getSlugForAdmin(string $adminClass, ?string $modelClass): ?string
    {
        return $this->slugs[$adminClass][$modelClass ?? ''] ?? null;
    }
}
