<?php

namespace FluentSupport\App\Modules\TicketImport;

use FluentSupport\App\Modules\PermissionManager;
use FluentSupport\Framework\Http\Request\Request;
use FluentSupport\Framework\Foundation\Policy;

/**
 * Policy for /ticket_importer: settings managers can import, deleting the
 * source plugin's data is gated per method.
 */
class ImportPolicy extends Policy
{
    /**
     * @param  \FluentSupport\Framework\Http\Request\Request $request
     * @return Boolean
     */
    public function verifyRequest(Request $request)
    {
        return PermissionManager::currentUserCan('fst_manage_settings');
    }

    /**
     * Deleting source tickets empties another plugin's tables (SupportCandy,
     * JS Help Desk) or deletes its posts (Awesome Support), so it needs a site
     * administrator on top of settings access.
     *
     * @param  \FluentSupport\Framework\Http\Request\Request $request
     * @return Boolean
     */
    public function deleteSourceTickets(Request $request)
    {
        // The router calls the per-method check instead of verifyRequest(), so re-apply it.
        return $this->verifyRequest($request) && current_user_can('manage_options');
    }
}
