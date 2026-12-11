<?php

namespace SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest;

/**
 * A subclass of a mapped controller. It isn't mapped itself.
 */
class TestMappedSubController extends TestMappedController
{
    private static string $url_segment = 'userdocs-form-extension-test-mapped-sub';
}
