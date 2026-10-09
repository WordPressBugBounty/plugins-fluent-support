<?php

namespace FluentSupport\App\Http\Controllers;

use FluentSupport\App\Models\MailBox;
use FluentSupport\App\Modules\PermissionManager;
use FluentSupport\App\Services\EmailNotification\Settings;
use FluentSupport\App\Services\Helper;
use FluentSupport\App\Services\MailerInbox\MailBoxService;
use FluentSupport\Framework\Http\Request\Request;

class MailBoxController extends Controller
{
    /**
     * @param MailBoxService $mailboxService
     * @return array
     */
    public function index(MailBoxService $mailboxService)
    {
        return $mailboxService->getMailBoxes();
    }

    /**
     * @param MailBox $mailBox
     * @param int $id
     * @return mixed
     */
    public function get( MailBox $mailBox, $id )
    {
        return [
            'mailbox' => $mailBox->getMailBox( $id )
        ];

    }


    /**
     * @param Request $request
     * @param MailBox $mailBox
     * @return array
     * @throws \FluentSupport\Framework\Validator\ValidationException
     */
    public function save(Request $request, MailBox $mailBox)
    {
        $data = wp_unslash( $request->get('business', null) );
        $data = $this->sanitizeMailboxData($data);

        $this->validate($data, [
            'name' => 'required',
            'email' => 'required'
        ]);

        return [
            'message' => __('Mailbox has been created successfully', 'fluent-support'),
            'mailbox' => $mailBox->createMailBox( $data )
        ];
    }

    /**
     * @param Request $request
     * @param MailBox $mailBox
     * @param int $id
     * @return array
     * @throws \Exception
     */
    public function update(Request $request, MailBox $mailBox, $id)
    {
        try{
            $data = wp_unslash( $request->get('business', null) );
            $data = $this->sanitizeMailboxData($data);

            $this->validate($data, [
                'name' => 'required',
                'email' => 'required'
            ]);

            return [
                'message' => __( 'Mailbox has been saved', 'fluent-support' ),
                'mailbox' => $mailBox->updateMailBox( $data, $id )
            ];
        }catch (\Exception $e){
            return [
                'message' => Helper::getSafeErrorMessage($e),
            ];
        }
    }

    /**
     * Tickets move to the mailbox given by fallback_id.
     *
     * @param Request $request
     * @param MailBoxService $mailBoxService
     * @param int $id
     * @throws \Exception
     * @return array
     */
    public function delete(Request $request, MailBoxService $mailBoxService, $id)
    {
        try {
            return $mailBoxService->deleteMailBox( $id, $request->getSafe('fallback_id', 'intval') );
        } catch (\Exception $e) {
            return [
                'message' => Helper::getSafeErrorMessage($e),
            ];
        }
    }


    /**
     * @param Request $request
     * @param MailBoxService $mailBoxService
     * @param int $id
     * @throws \Exception
     * @return array
     */
    public function moveTickets(Request $request, MailBoxService $mailBoxService, $id)
    {
        try {
            $data = $request->only(['ticket_ids', 'new_box_id', 'move_type']);

            // Current-user mailbox access. Checked here rather than inside
            // MailBoxService::moveTickets(), which is also called by Pro
            // workflows and MCP on behalf of an automation/agent-tool call
            // that isn't the logged-in browser session.
            $restrictedForCurrentUser = array_map('intval', PermissionManager::getRestrictedMailboxIds());
            if (in_array((int) $data['new_box_id'], $restrictedForCurrentUser, true)) {
                return $this->sendError(__('You do not have access to the specified mailbox', 'fluent-support'));
            }

            return $mailBoxService->moveTickets( $data, $id );
        } catch (\Exception $e) {
            return $this->sendError(Helper::getSafeErrorMessage($e));
        }
    }

    /**
     * @param Request $request
     * @param Settings $settings
     * @param int $id
     * @return array
     */
    public function getEmailSettings(Request $request, Settings $settings, $id)
    {
        $box = MailBox::findOrFail($id);
        $emailType = $request->getSafe('email_type', 'sanitize_text_field');

        return [
            'email_settings' => $settings->getBoxEmailSettings($box, $emailType)
        ];
    }

    /**
     * @param MailBoxService $mailBoxService
     * @param int $id
     * @return array
     */
    public function getEmailsSetups( MailBoxService $mailBoxService, $id )
    {
       return $mailBoxService->getEmailsSetups($id);
    }

    /**
     * @param Request $request
     * @param MailBoxService $mailBoxService
     * @param int $id
     * @return array
     * @throws \FluentSupport\Framework\Validator\ValidationException
     */
    public function saveEmailSettings( Request $request, MailBoxService $mailBoxService, $id )
    {
        $data = wp_unslash($request->get('email_settings', null));
        $data = is_array($data) ? [
            'key'              => isset($data['key']) ? sanitize_key($data['key']) : '',
            'title'            => isset($data['title']) ? sanitize_text_field($data['title']) : '',
            'email_subject'    => isset($data['email_subject']) ? sanitize_text_field($data['email_subject']) : '',
            'email_body'       => isset($data['email_body']) ? wp_kses_post($data['email_body']) : '',
            'status'           => isset($data['status']) ? sanitize_text_field($data['status']) : '',
            'can_edit_subject' => isset($data['can_edit_subject']) ? sanitize_text_field($data['can_edit_subject']) : '',
            'send_attachments' => isset($data['send_attachments']) ? sanitize_text_field($data['send_attachments']) : '',
        ] : [];

        $emailType = $request->getSafe('email_type', 'sanitize_text_field');

        $this->validate($data, [
            'email_subject' => 'required',
            'email_body' => 'required'
        ]);

        return $mailBoxService->saveEmailSettings( $emailType, $id, $data );
    }

    /**
     * @param MailBoxService $mailBoxService
     * @param int $id
     * @return array
     */
    public function setAsDefault( MailBoxService $mailBoxService, $id )
    {
        return $mailBoxService->setAsDefault( $id );
    }

    /**
     * @param Request $request
     * @param MailBoxService $mailBoxService
     * @param int $id
     * @return array
     */
    public function getTickets(Request $request, MailBoxService $mailBoxService, $id)
    {
        $filters = $request->get('filters', null);
        $filters = is_array($filters) ? [
            'status_type'  => isset($filters['status_type']) ? sanitize_text_field($filters['status_type']) : '',
            'customer_id'  => isset($filters['customer_id']) ? intval($filters['customer_id']) : 0,
            'product_id'   => isset($filters['product_id']) ? intval($filters['product_id']) : 0,
            'mailbox_id'   => isset($filters['mailbox_id']) ? intval($filters['mailbox_id']) : 0,
            'ticket_title' => isset($filters['ticket_title']) ? sanitize_text_field($filters['ticket_title']) : '',
            'notes'        => isset($filters['notes']) ? sanitize_text_field($filters['notes']) : '',
        ] : [];

        return $mailBoxService->getTickets( $filters, $id );
    }

    /**
     * @param mixed $data
     * @return array
     */
    private function sanitizeMailboxData($data)
    {
        if (!is_array($data)) {
            return [];
        }

        $sanitized = [
            'name'         => isset($data['name']) ? sanitize_text_field($data['name']) : '',
            'email'        => isset($data['email']) ? sanitize_email($data['email']) : '',
            'box_type'     => isset($data['box_type']) ? sanitize_key($data['box_type']) : '',
            'mapped_email' => isset($data['mapped_email']) ? sanitize_email($data['mapped_email']) : '',
            'email_footer' => isset($data['email_footer']) ? wp_kses_post($data['email_footer']) : '',
            'is_default'   => isset($data['is_default']) ? sanitize_text_field($data['is_default']) : 'no',
        ];

        if (isset($data['settings']) && is_array($data['settings'])) {
            $sanitized['settings'] = map_deep($data['settings'], 'sanitize_text_field');
            // Re-sanitize as an email, not plain text.
            if (isset($data['settings']['admin_email_address'])) {
                $sanitized['settings']['admin_email_address'] = sanitize_email($data['settings']['admin_email_address']);
            }
        }

        return $sanitized;
    }
}
