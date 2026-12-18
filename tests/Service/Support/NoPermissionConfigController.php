<?php

namespace Pimcore\Bundle\DataHubBundle\Tests\Service\Support;

use Pimcore\Bundle\DataHubBundle\Controller\ConfigController;

class NoPermissionConfigController extends ConfigController
{
    public function __construct()
    {
    }

    protected function checkPermissionsHasOneOf(array $permissions): void
    {
    }

    protected function checkPermission(string $permission): void
    {
    }
}
