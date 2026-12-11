<?php

namespace FluentSupport\App\Http\Policies;

use FluentSupport\App\Modules\PermissionManager;
use FluentSupport\Framework\Http\Request\Request;
use FluentSupport\Framework\Foundation\Policy;

class MyReportPolicy extends Policy
{
    /**
     * Any agent permission is enough: the controller only reads the current agent's numbers.
     *
     * @param \FluentSupport\Framework\Http\Request\Request $request
     * @return Boolean
     */
    public function verifyRequest(Request $request)
    {
        $status = PermissionManager::userCan(PermissionManager::pluginPermissions());

        return apply_filters('fluent_support/agent_has_access', $status, $request);
    }
}
