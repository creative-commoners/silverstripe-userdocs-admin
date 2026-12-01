<?php

namespace SilverStripe\UserDocs\Tests\Forms\UserDocsFormExtensionTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

class TestRecord extends DataObject implements TestOnly
{
    private static string $table_name = 'UserDocsFormExtensionTest_TestRecord';
}
