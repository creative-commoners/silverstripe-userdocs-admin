<?php

namespace SilverStripe\UserDocs\Tests\Admin\UserDocsLeftAndMainExtensionTest;

use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Dev\TestOnly;
use SilverStripe\UserDocs\Tests\DocClasses\ChildRecord;
use SilverStripe\UserDocs\Tests\DocClasses\OtherRecord;
use SilverStripe\UserDocs\Tests\DocClasses\ParentRecord;

class TestModelAdmin extends ModelAdmin implements TestOnly
{
    private static $url_segment = 'userdocs-test-model-admin';

    /**
     * Some subclasses of ModelAdmin give tabs without a dataClass, which use the tab as the model class.
     */
    public function getManagedModels()
    {
        return [
            'first-tab' => ['dataClass' => ChildRecord::class, 'title' => 'First'],
            ParentRecord::class => ['title' => 'Parents'],
            'tab-without-docs' => ['dataClass' => OtherRecord::class, 'title' => 'Other'],
        ];
    }
}
