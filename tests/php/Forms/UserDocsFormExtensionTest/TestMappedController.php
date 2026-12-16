<?php

namespace SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest;

use SilverStripe\Admin\AdminController;
use SilverStripe\Dev\TestOnly;

/**
 * An admin controller whose forms use the doc for another class.
 */
class TestMappedController extends AdminController implements TestOnly
{
    private static string $url_segment = 'userdocs-form-extension-test-mapped';
}
