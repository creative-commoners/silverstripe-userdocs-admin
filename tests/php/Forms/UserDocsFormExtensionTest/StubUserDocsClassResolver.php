<?php

namespace SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\UserDocs\Admin\UserDocsClassResolver;

/**
 * A resolver with a fixed slug for each class, so no docs need to be read.
 */
class StubUserDocsClassResolver extends UserDocsClassResolver implements TestOnly
{
    private array $slugs;

    /**
     * @param array $slugs Slugs keyed by class name
     */
    public function __construct(array $slugs)
    {
        $this->slugs = $slugs;
    }

    public function getSlugForClass(string $class): ?string
    {
        return $this->slugs[$class] ?? null;
    }

    public function getSlugsForClass(string $class): array
    {
        $slug = $this->slugs[$class] ?? null;
        return $slug === null ? [] : [$slug];
    }
}
