<?php

namespace SilverStripe\UserDocs\Tests\Admin\UserDocsLeftAndMainExtensionTest;

use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Dev\TestOnly;
use SilverStripe\UserDocs\Tests\DocClasses\ChildRecord;

class TestAdmin extends LeftAndMain implements TestOnly
{
    private static $url_segment = 'userdocs-test-admin';

    private static $model_class = ChildRecord::class;
}
