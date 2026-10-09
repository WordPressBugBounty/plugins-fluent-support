<?php

namespace FluentSupport\App\Http\Controllers;

use FluentSupport\App\Modules\PermissionManager;
use FluentSupport\Framework\Http\Controller as BaseController;

abstract class Controller extends BaseController
{
    /**
     * Draft-only agents (fst_draft_reply) can't perform mutating actions.
     *
     * @throws \Exception
     */
    protected function ensureCanManageTickets()
    {
        if (PermissionManager::canManageTickets()) {
            return;
        }

        throw new \Exception(
            esc_html__('You do not have permission to perform this action.', 'fluent-support')
        );
    }

    /**
     * Enforces the agent's ticket visibility level.
     *
     * @param object $ticket
     * @throws \Exception
     */
    protected function ensureCanAccessTicket($ticket)
    {
        if (PermissionManager::canAccessTicket($ticket)) {
            return;
        }

        throw new \Exception(
            esc_html__('Sorry, You do not have permission to this ticket', 'fluent-support'),
            403
        );
    }
}
