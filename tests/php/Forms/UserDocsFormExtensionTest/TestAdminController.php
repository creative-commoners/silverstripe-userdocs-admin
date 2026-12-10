<?php

namespace SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest;

use SilverStripe\Admin\AdminController;
use SilverStripe\Dev\TestOnly;

/**
 * An admin controller that is not a LeftAndMain.
 */
class TestAdminController extends AdminController implements TestOnly
{
    private static string $url_segment = 'userdocs-form-extension-test-admin';
}
