<?php

namespace SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest;

use SilverStripe\Control\Controller;
use SilverStripe\Dev\TestOnly;

/**
 * A controller outside the CMS.
 */
class TestController extends Controller implements TestOnly
{
    private static string $url_segment = 'userdocs-form-extension-test';
}
