<?php

namespace FluentSupport\App\Http\Controllers;

use FluentSupport\App\Models\Agent;
use FluentSupport\App\Models\Attachment;
use FluentSupport\App\Models\Meta;
use FluentSupport\App\Models\Customer;
use FluentSupport\Framework\Http\Request\Request;
use FluentSupport\Framework\Support\Arr;
use FluentSupport\App\Http\Requests\TicketRequest;
use FluentSupport\App\Http\Requests\TicketResponseRequest;
use FluentSupport\App\Models\Conversation;
use FluentSupport\App\Models\Product;
use FluentSupport\App\Models\Ticket;
use FluentSupport\App\Services\FluentCRMServices;
use FluentSupport\App\Services\Helper;
use FluentSupport\App\Services\ProfileInfoService;
use FluentSupport\App\Services\TicketHelper;
use FluentSupport\App\Services\TicketQueryService;
use FluentSupport\App\Modules\PermissionManager;
use FluentSupport\App\Services\Tickets\AgentTicketAccess;
use FluentSupport\App\Services\Tickets\ResponseService;
use FluentSupport\App\Models\AgentGroup;
use FluentSupport\App\Services\Tickets\TicketService;
use FluentSupport\App\Services\Tickets\TicketStats;
use FluentSupport\App\Services\Integrations\FluentBooking\FluentBookingService;

/**
 * Agent-side REST endpoints for tickets.
 */
class TicketController extends Controller
{
    /**
     * Most tickets one bulk request may change. Above the largest list page
     * size (150), so a full page always fits.
     */
    const MAX_BULK_TICKETS = 200;

    /**
     * Current user's profile, permissions and optionally the portal settings.
     *
     * @param Request $request
     * @return array
     */
    public function me(Request $request)
    {
        $user = wp_get_current_user();
        $requestData = $request->all();
        $sanitizedRequest = [];
        foreach ($requestData as $key => $value) {
            if (is_array($value)) {
                $sanitizedRequest[$key] = map_deep($value, 'sanitize_text_field');
            } else {
                $sanitizedRequest[$key] = sanitize_text_field($value);
            }
        }

        $settings = [
            'user_id'     => $user->ID,
            'email'       => $user->user_email,
            'person'      => Helper::getAgentByUserId($user->ID),
            'permissions' => PermissionManager::currentUserPermissions(),
            'request'     => $sanitizedRequest
        ];

        if ($request->getSafe('with_portal_settings', 'sanitize_text_field')) {
            $mimeHeadings = Helper::getAcceptedMimeHeadings();
            $businessSettings = (new \FluentSupport\App\Services\EmailNotification\Settings())->globalBusinessSettings();
            $maxFileSize = absint($businessSettings['max_file_size']);

            $portalSettings = [
                'support_products'           => \FluentSupport\App\Models\Product::select(['id', 'title'])->orderedByTitle()->get(),
                'customer_ticket_priorities' => Helper::customerTicketPriorities(),
                'has_file_upload'            => !!Helper::ticketAcceptedFileMiles(),
                'has_rich_text_editor'       => true,
                'max_file_size'              => $maxFileSize,
                'mime_headings'              => $mimeHeadings
            ];

            $portalSettings = apply_filters('fluent_support/customer_portal_vars', $portalSettings);
            $settings['portal_settings'] = $portalSettings;
        }

        return $settings;
    }

    /**
     * @param Request $request
     * @return array
     */
    public function index(Request $request)
    {
        $filterType = $request->getSafe('filter_type', 'sanitize_text_field', 'simple');

        $queryArgs = [
            'with'        => [],
            'filter_type' => $filterType,
            'sort_by'     => sanitize_sql_orderby($request->getSafe('order_by', 'sanitize_text_field', 'id')),
            'sort_type'   => $request->getSafe('order_type', 'sanitize_text_field', 'DESC') == 'DESC' ? 'DESC' : 'ASC',
        ];

        if ($filterType == 'advanced') {
            $advanced_filters = map_deep($request->get('advanced_filters', []), 'sanitize_text_field');
            $queryArgs['filters_groups_raw'] = json_decode($advanced_filters, true);
        } else {
            $queryArgs['simple_filters'] = map_deep($request->get('filters', []), 'sanitize_text_field');
            $queryArgs['search'] = trim($request->getSafe('search', 'sanitize_text_field', ''));

            if ($customerId = $request->getSafe('customer_id', 'intval')) {
                $queryArgs['customer_id'] = $customerId;
            }
        }

        $ticketsModel = (new TicketQueryService($queryArgs))->getModel();

        $ticketsModel = $ticketsModel->with([
            'customer'         => function ($query) {
                $query->select(['first_name', 'last_name', 'email', 'id', 'avatar']);
            }, 'agent'         => function ($query) {
                $query->select(['first_name', 'last_name', 'email', 'avatar', 'id']);
            },
            'mailbox',
            'product',
            'tags',
            'preview_response' => function ($query) {
                $query->latest('id');
            }
        ]);

        do_action_ref_array('fluent_support/tickets_query_by_permission_ref', [&$ticketsModel, false]);

        $tickets = $ticketsModel->paginate();

        // Pages can be walked to the end, so rows carry names and photos. Emails need
        // fst_sensitive_data, as the Customers list does; without it the customer's
        // email is on the single-ticket view only. Email and avatar stay loaded
        // because the photo URL is built from them.
        $personFields = ['id', 'first_name', 'last_name', 'full_name', 'photo'];
        if (PermissionManager::currentUserCan('fst_sensitive_data')) {
            $personFields[] = 'email';
        }

        foreach ($tickets as $ticket) {
            if ($ticket->customer) {
                $ticket->customer->setVisible($personFields);
            }
            if ($ticket->agent) {
                $ticket->agent->setVisible($personFields);
            }
            if ($ticket->mailbox) {
                $ticket->mailbox->setVisible(['id', 'name']);
            }
        }

        $perPage = $request->getSafe('per_page', 'intval', 15);

        // Small pages come from the board view, which shows live activity.
        if ($perPage < 15) {
            TicketHelper::loadBatchLiveActivities($tickets);
        }

        return [
            'tickets' => $tickets
        ];
    }

    /**
     * Counts for the ticket list sidebar views, limited to tickets the current agent can see.
     *
     * @return array
     */
    public function getSidebarCounts()
    {
        $agent = Helper::getAgentByUserId();

        if (!$agent) {
            return $this->sendError([
                'message' => __('Sorry, you do not have permission to view tickets.', 'fluent-support')
            ], 403);
        }

        return [
            'counts' => (new TicketStats())->getSidebarCounts($agent)
        ];
    }

    /**
     * Create a ticket, creating the customer and optionally a WP user first.
     *
     * @param TicketRequest $request
     * @return array
     */
    public function createTicket(TicketRequest $request)
    {
        try {
            $data = $request->sanitize();
            $ticketData = $data['ticket'];
            $maybeNewCustomer = Arr::get($data, 'newCustomer', []);

            if (!empty($data['attachments'])) {
                $ticketData['attachments'] = $data['attachments'];
            }

            if (empty($ticketData['customer_id'])) {
                $createdUserId = false;

                if (Arr::get($ticketData, 'create_wp_user') == 'yes' && !empty($maybeNewCustomer['username'])) {
                    if (!username_exists($maybeNewCustomer['username'])) {
                        $authController = new AuthController();
                        $createdUserId = $authController->createUser($maybeNewCustomer);
                        $authController->maybeUpdateUser($createdUserId, $maybeNewCustomer);
                    }
                }

                $email = Arr::get($maybeNewCustomer, 'email');
                if (!$email || !is_email($email)) {
                    return $this->sendError([
                        'message' => __('A valid email is required to create a ticket', 'fluent-support')
                    ]);
                }

                $existingCustomer = Customer::where('email', $email)->first();

                if ($existingCustomer) {
                    $ticketData['customer_id'] = $existingCustomer->id;
                } else {
                    $customerData = Arr::only($maybeNewCustomer, (new Customer())->getFillable());
                    $customerData['user_id'] = $createdUserId;
                    $customerData = array_filter($customerData);

                    $createCustomer = Customer::create($customerData);

                    if (!$createCustomer || !$createCustomer->exists) {
                        return $this->sendError([
                            'message' => __('Customer could not be created', 'fluent-support')
                        ]);
                    }

                    do_action('fluent_support/customer_created', $createCustomer);

                    $ticketData['customer_id'] = $createCustomer->id;
                }
            }

            $customer = Customer::findOrFail($ticketData['customer_id']);

            $createdTicket = (new TicketService())->storeTicket($ticketData, $customer);

            return [
                'message' => __('Ticket has been created successfully', 'fluent-support'),
                'ticket'  => $createdTicket
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param Request $request
     * @param int $ticket_id
     * @return array
     */
    public function getTicket(Request $request, $ticket_id)
    {
        try {
            $agent = Helper::getAgentByUserId();

            $defaultWith = ['customer', 'agent', 'product', 'mailbox', 'tags', 'attachments' => function ($q) {
                $q->where('status', 'active');
            }];

            // `with` may only narrow the default relations. The access check covers this
            // ticket alone, so a nested name like customer.tickets would expose tickets
            // outside the agent's scope.
            $requestedWith = $request->get('with');
            $ticketWith = [];
            if (is_array($requestedWith)) {
                foreach ($requestedWith as $relation) {
                    if (!is_string($relation)) {
                        continue;
                    }
                    if (isset($defaultWith[$relation])) {
                        $ticketWith[$relation] = $defaultWith[$relation];
                    } elseif (in_array($relation, $defaultWith, true)) {
                        $ticketWith[] = $relation;
                    }
                }
            }

            if (!$ticketWith) {
                $ticketWith = $defaultWith;
            }

            $ticket = Ticket::with($ticketWith)->findOrFail($ticket_id);

            $ticket->load(['responses' => function ($q) {
                $q->with([
                    'person',
                    'ccinfo',
                    'attachments' => function ($q) {
                        $q->where('status', 'active');
                    }
                ]);
            }]);

            $restrictedBusinessBoxes = PermissionManager::getRestrictedMailboxIds();

            if (in_array($ticket->mailbox_id, $restrictedBusinessBoxes)) {
                throw new \Exception(esc_html__('Ticket cannot be fetched due to restricted mailbox', 'fluent-support'), 403);
            }

            $this->ensureCanAccessTicket($ticket);

            if ($ticket->customer) {
                $customFieldsKey = Helper::getCustomRegistrationFieldKeys();
                $ticket->customer->custom_field_keys = $customFieldsKey;

                if ($ticket->customer->user_id) {
                    $customFieldKeysUsingHook = apply_filters('fluent_support/custom_registration_form_fields_key', []);
                    if (!empty($customFieldKeysUsingHook)) {
                        $allUserMeta = get_user_meta($ticket->customer->user_id);
                        foreach ($customFieldKeysUsingHook as $key) {
                            if (isset($allUserMeta[$key][0]) && $allUserMeta[$key][0]) {
                                $ticket->customer->$key = $allUserMeta[$key][0];
                            }
                        }
                    }
                }

                $ticket->customer->profile_edit_url = $ticket->customer->getUserProfileEditUrl();
            }

            if ($ticket->status == 'closed') {
                $ticket->load('closed_by_person');
            }

            if (defined('FLUENTSUPPORTPRO_PLUGIN_VERSION') && Helper::isAgentFeedbackEnabled()) {
                $responseIds = $ticket->responses->pluck('id')->toArray();
                $feedbacks = Meta::where('object_type', 'conversation_meta')
                    ->where('key', 'agent_feedback_ratings')
                    ->whereIn('object_id', $responseIds)
                    ->get()
                    ->keyBy('object_id');

                foreach ($ticket->responses as $response) {
                    if ($feedbacks->has($response->id)) {
                        $response->agent_feedback = $feedbacks->get($response->id)->value;
                    }
                }
            }

            $contents = ['ticket' => $ticket->content];
            foreach ($ticket->responses as $response) {
                $contents['response_' . $response->id] = $response->content;
            }

            $contents = Helper::refreshSignedAttachmentUrlsInContents($contents, $ticket->id);
            $ticket->content = $contents['ticket'];

            foreach ($ticket->responses as $response) {
                $responseKey = 'response_' . $response->id;
                if (isset($contents[$responseKey])) {
                    $response->content = $contents[$responseKey];
                }

                $responseContent = apply_filters(
                    'fluent_support/response_content_before_render',
                    $response->content,
                    $response,
                    $ticket
                );

                if ($response->conversation_type === 'note') {
                    $responseContent = wpautop($responseContent, false);
                } else {
                    $responseContent = links_add_target(make_clickable(wpautop($responseContent, false)));
                }


                $response->content = apply_filters(
                    'fluent_support/response_content_after_render',
                    $responseContent,
                    $response,
                    $ticket
                );

                if (!empty($response->ccinfo)) {
                    $val = Helper::safeUnserialize($response->ccinfo->value);
                    if (isset($val['cc_email']) && !empty($val['cc_email'])) {
                        $response->cc_info = $val['cc_email'];
                    } else {
                        $response->cc_info = '';
                    }
                } else {
                    $response->cc_info = '';
                }
            }

            $ticketContent = apply_filters(
                'fluent_support/ticket_content_before_render',
                $ticket->content,
                $ticket
            );

            $ticketContent = links_add_target(make_clickable(wpautop($ticketContent, false)));

            $ticket->content = apply_filters(
                'fluent_support/ticket_content_after_render',
                $ticketContent,
                $ticket
            );

            $ticket->live_activity = TicketHelper::getActivity($ticket->id, $agent->id);

            $ccInfo = $ticket->getSettingsValue('cc_email', []);
            $ticket->carbon_copy = !empty($ccInfo) ? implode(', ', $ccInfo) : '';

            if (defined('FLUENTSUPPORTPRO')) {
                $ticket->custom_fields = $ticket->customData('admin', true);
            }

            // Set when an agent opened the ticket on the customer's behalf.
            if ($ticket->created_by) {
                $ticket->load('created_by_person');
                if ($ticket->created_by_person) {
                    $isAgentInitiated = $ticket instanceof Ticket && $ticket->isAgentInitiated();
                    $ticket->created_by_agent = [
                        'id'        => $ticket->created_by_person->id,
                        'full_name' => $ticket->created_by_person->full_name,
                        'agent_initiated' => $isAgentInitiated,
                    ];
                }
                $ticket->unsetRelation('created_by_person');
            }

            foreach ($ticket->responses as $response) {
                $this->showPersonDisplayFields($response->person);
            }

            if ($ticket->relationLoaded('agent')) {
                $this->showPersonDisplayFields($ticket->agent);
            }

            if ($ticket->relationLoaded('closed_by_person')) {
                $this->showPersonDisplayFields($ticket->closed_by_person);
            }

            $data = [
                'ticket'    => $ticket,
                'responses' => $ticket->responses,
                'agent_id'  => $agent->id
            ];

            if (defined('FLUENTSUPPORTPRO') && $ticket->watchers) {
                $data['watchers'] = TicketHelper::getWatchers($ticket->watchers);
            }

            $withData = $request->get('with_data', null);
            $withDataArray = is_array($withData) ? map_deep($withData, 'sanitize_text_field') : [];

            if (defined('FLUENTCRM') && in_array('fluentcrm_profile', $withDataArray)) {
                $data['fluentcrm_profile'] = Helper::getFluentCrmContactData($ticket->customer);
            }

            return $data;
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    public function getMentionableAgents(Request $request, $ticket_id)
    {
        try {
            $ticket = Ticket::findOrFail($ticket_id);

            if (in_array($ticket->mailbox_id, PermissionManager::getRestrictedMailboxIds())) {
                throw new \Exception(esc_html__('Ticket cannot be fetched due to restricted mailbox', 'fluent-support'), 403);
            }

            $this->ensureCanAccessTicket($ticket);

            $search = trim($request->getSafe('search', 'sanitize_text_field', ''));
            $limit = min(max(absint($request->getSafe('limit', 'intval', 20)), 1), 50);

            return [
                'agents' => $this->getMentionableAgentList($ticket, $search, $limit)
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    protected function getMentionableAgentList($ticket, $search, $limit)
    {
        $allAgents = Agent::select(['id', 'first_name', 'last_name', 'email', 'user_id'])
            ->mentionBy($search)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        if ($allAgents->isEmpty()) {
            return [];
        }

        $restrictions = $this->getAgentRestrictionsMap($allAgents->pluck('id')->all());
        $ticketAccess = new AgentTicketAccess();
        $results = [];

        foreach ($allAgents as $agent) {
            if (!$ticketAccess->canAccess($agent, $ticket, $restrictions[$agent->id] ?? [])) {
                continue;
            }

            $results[] = [
                'id'         => strval($agent->id),
                'first_name' => $agent->first_name,
                'last_name'  => $agent->last_name,
                'email'      => $agent->email,
            ];

            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    protected function getAgentRestrictionsMap(array $agentIds)
    {
        if (!$agentIds) {
            return [];
        }

        $metas = Meta::where('object_type', 'person_meta')
            ->where('key', 'agent_restrictions')
            ->whereIn('object_id', $agentIds)
            ->get();

        $restrictions = [];
        foreach ($metas as $meta) {
            $restrictions[$meta->object_id] = Helper::safeUnserialize($meta->value) ?: [];
        }

        return $restrictions;
    }

    /**
     * @param TicketResponseRequest $request
     * @param int $ticket_id
     * @return array
     * @throws \FluentSupport\Framework\Validator\ValidationException
     */
    public function createResponse(TicketResponseRequest $request, $ticket_id)
    {
        $data = $request->sanitize();

        try {
            $convoType = Arr::get($data, 'conversation_type', 'response');
            $isDraft = $convoType === 'draft_response';

            // close_ticket always needs manage rights, even on an otherwise-permitted draft save.
            if (!$isDraft || Arr::get($data, 'close_ticket') == 'yes') {
                $this->ensureCanManageTickets();
            }

            $agent = Helper::getAgentByUserId();

            if (!$agent) {
                return $this->sendError([
                    'message' => __('Sorry, You do not have permission. Please add yourself as support agent first', 'fluent-support')
                ]);
            }

            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            if ($convoType === 'response' && $request->getSafe('force_send', 'sanitize_text_field') !== 'yes') {
                $lastSeenId = $request->get('last_conversation_id');
                $newerResponses = $lastSeenId === null || $lastSeenId === '' ? [] : $this->responsesAddedSince($ticket, (int) $lastSeenId, $agent);
                if ($newerResponses) {
                    return $this->sendError([
                        'code'          => 'fs_newer_responses',
                        'message'       => __('Someone replied to this ticket while you were writing.', 'fluent-support'),
                        'new_responses' => $newerResponses
                    ], 409);
                }
            }

            $responseData = (new ResponseService())->createResponse($data, $agent, $ticket);

            $responseData['response']->content = Helper::refreshSignedAttachmentUrls($responseData['response']->content, $ticket->id);
            $responseData['response']->load([
                'attachments' => function ($q) {
                    $q->where('status', 'active');
                }
            ]);
            $responseData['response']->content = wpautop($responseData['response']->content, false);
            $this->showPersonDisplayFields($responseData['response']->person);
            $this->loadClosedByPerson($responseData['ticket']);

            return [
                'message'     => __('Response has been added', 'fluent-support'),
                'response'    => $responseData['response'],
                'ticket'      => $responseData['ticket'],
                'update_data' => $responseData['update_data']
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    public function getFluentBookingEventTypes()
    {
        try {
            // All FluentBooking endpoints need manage permission. View-only agents can't book meetings.
            $this->ensureCanManageTickets();

            $service = new FluentBookingService();
            $eventTypes = $service->getEventTypes();

            return [
                'status'      => $service->getStatus($eventTypes),
                'event_types' => $eventTypes
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    public function createFluentBookingLink(Request $request, $ticket_id)
    {
        try {
            $this->ensureCanManageTickets();

            $ticket = Ticket::with('customer')->findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $eventId = $request->getSafe('event_type_id', 'intval');

            if (!$eventId) {
                throw new \Exception(esc_html__('Please select a FluentBooking event type.', 'fluent-support'));
            }

            return (new FluentBookingService())->createBookingLink(
                $ticket,
                $eventId,
                wp_kses_post(Helper::decodeNonMarkupEntities($request->get('message'))),
                $request->get('selected_slots', []),
                $request->getSafe('timezone', 'sanitize_text_field', '')
            );
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    public function getFluentBookingAvailability(Request $request, $ticket_id)
    {
        try {
            $this->ensureCanManageTickets();

            $ticket = Ticket::with('customer')->findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $eventId = $request->getSafe('event_type_id', 'intval');

            if (!$eventId) {
                throw new \Exception(esc_html__('Please select a FluentBooking event type.', 'fluent-support'));
            }

            return [
                'availability' => (new FluentBookingService())->getAvailabilitySlots(
                    $eventId,
                    $request->getSafe('range', 'sanitize_key', 'next_3_days'),
                    $request->getSafe('timezone', 'sanitize_text_field'),
                    $request->getSafe('duration', 'intval'),
                    $ticket,
                    $request->get('selected_dates', []),
                    $request->getSafe('calendar_month', 'sanitize_text_field', '')
                )
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    public function getFluentBookingMeetings($ticket_id)
    {
        try {
            $this->ensureCanManageTickets();

            $ticket = Ticket::with('customer')->findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            return [
                'meetings' => (new FluentBookingService())->getTicketMeetings($ticket)
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param TicketResponseRequest $request
     * @param int $ticket_id
     * @return array
     * @throws \FluentSupport\Framework\Validator\ValidationException
     */
    public function createOrUpdatDraft(TicketResponseRequest $request, $ticket_id)
    {
        $data = $request->sanitize();

        try {
            $agent = Helper::getAgentByUserId();

            if (!$agent) {
                return $this->sendError([
                    'message' => __('Sorry, You do not have permission. Please add yourself as support agent first', 'fluent-support')
                ]);
            }

            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $key = 'ticket_no_' . $ticket_id . '_agent_id_' . $agent->id . '_response_draft';
            $previousDraft = Meta::where('key', $key)->first();

            // Update only a draft that exists: a stale draftID (discarded, or from another ticket) would
            // otherwise update nothing and the draft would never be saved.
            if ($previousDraft) {
                Meta::where('key', $key)->update([
                    'value' => maybe_serialize($data)
                ]);

                return [
                    'message' => __('Draft has been updated', 'fluent-support'),
                    // Return the stored ID so a box that lost it (remounted before its first save returned) gets it back.
                    'draftID' => $previousDraft->id
                ];
            }

            $draftID = Meta::insertGetId([
                'object_type' => '_fs_auto_draft',
                'object_id'   => $ticket_id,
                'key'         => $key,
                'value'       => maybe_serialize($data)
            ]);

            return [
                'message' => __('Draft has been added', 'fluent-support'),
                'draftID' => $draftID
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    public function getDraft($ticket_id)
    {
        try {
            $agent = Helper::getAgentByUserId();

            if (!$agent) {
                return $this->sendError([
                    'message' => __('Sorry, You do not have permission. Please add yourself as support agent first', 'fluent-support')
                ]);
            }

            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $key = 'ticket_no_' . $ticket_id . '_agent_id_' . $agent->id . '_response_draft';

            $draft = Meta::where([
                'object_type' => '_fs_auto_draft',
                'key'         => $key,
            ])->first();

            if ($draft) {
                $draft->value = Helper::safeUnserialize($draft->value);
            }

            return [
                'draft' => $draft
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    public function deleteDraft($draft_id)
    {
        $draft_id = intval($draft_id);

        try {
            $agent = Helper::getAgentByUserId();

            if (!$agent) {
                return $this->sendError([
                    'message' => __('You do not have permission to perform this action', 'fluent-support'),
                ]);
            }

            $draft = Meta::where('id', $draft_id)
                ->where('object_type', '_fs_auto_draft')
                ->first();

            if (!$draft) {
                return $this->sendError([
                    'message' => __('Draft not found', 'fluent-support'),
                ]);
            }

            // Managers can delete other agents' drafts, but only on tickets they can access.
            $ticket = Ticket::findOrFail($draft->object_id);

            $this->ensureCanAccessTicket($ticket);

            // The draft key embeds the owning agent's id.
            $isOwnDraft = strpos($draft->key, '_agent_id_' . $agent->id . '_') !== false;

            if (!$isOwnDraft && !PermissionManager::canManageTickets()) {
                return $this->sendError([
                    'message' => __('You do not have permission to delete this draft', 'fluent-support'),
                ]);
            }

            $draft->delete();

            return [
                'message' => __('Discard draft successfully', 'fluent-support'),
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * The customer's other tickets, plus extra profile widgets on request.
     *
     * @param Request $request
     * @param int $ticket_id
     * @return array
     */
    public function getTicketWidgets(Request $request, $ticket_id)
    {
        try {
            $ticket = Ticket::with('customer')->findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $perPage = max(1, absint(apply_filters('fluent_support/previous_ticket_widgets_limit', 5)));
            $page    = max(1, absint($request->get('page', 1)));
            $offset  = ($page - 1) * $perPage;

            $baseQuery = Ticket::where('id', '!=', $ticket_id)
                ->where('customer_id', $ticket->customer_id);

            (new AgentTicketAccess())->applyAccessScope($baseQuery);

            $total = $baseQuery->count();

            $otherTickets = (clone $baseQuery)
                ->select(['id', 'title', 'status', 'ticket_number', 'serial_number', 'created_at', 'updated_at'])
                ->latest('id')
                ->limit($perPage)
                ->offset($offset)
                ->get();

            $response = [
                'other_tickets'       => $otherTickets,
                'other_tickets_total' => $total,
                'other_tickets_more'  => ($offset + $perPage) < $total,
            ];

            if (in_array('extra_widgets', $request->get('with', []))) {
                $response['extra_widgets'] = ProfileInfoService::getProfileExtraWidgets($ticket->customer);
            }

            return $response;
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param Request $request
     * @param int $ticket_id
     * @return array
     */
    public function updateTicketProperty(Request $request, $ticket_id)
    {
        try {
            $assigner = Helper::getAgentByUserId();
            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $propName = $request->getSafe('prop_name', 'sanitize_text_field');
            $propValue = $request->getSafe('prop_value', 'sanitize_text_field');

            // prop_name is assigned straight onto the model, so it must be allowlisted.
            if (!in_array($propName, $this->updatableTicketProperties(), true)) {
                throw new \Exception(esc_html__('This ticket property cannot be updated.', 'fluent-support'), 403);
            }

            $propValue = $this->sanitizeTicketProperty($ticket, $propName, $propValue);

            $prevValue = $ticket->{$propName};

            if ($propName && $propValue !== null && $prevValue != $propValue) {
                $ticket->{$propName} = $propValue;
                $ticket->save();

                // Logged like the close/reopen flows do.
                if ($propName === 'status') {
                    $statuses = Helper::ticketStatuses();
                    $fromLabel = isset($statuses[$prevValue]) ? $statuses[$prevValue] : $prevValue;
                    $toLabel = isset($statuses[$propValue]) ? $statuses[$propValue] : $propValue;

                    $internalNote = sprintf(
                        /* translators: an activity line shown after the person's name ("Sarah changed the status from New to Active"); 1: previous status, 2: new status */
                        __('changed the status from %1$s to %2$s', 'fluent-support'),
                        esc_html($fromLabel),
                        esc_html($toLabel)
                    );

                    Conversation::create([
                        'ticket_id'         => $ticket->id,
                        'person_id'         => $assigner->id,
                        'conversation_type' => 'internal_info',
                        'content'           => $internalNote
                    ]);
                }
            }

            $updateData = [];

            if ($propName == 'product_id') {
                $ticket->load('product');
                $updateData['product'] = $ticket->product;
            } else if ($propName == 'agent_id') {
                $previousAgentId = (int) $prevValue;
                $ticket->load('agent');
                $updateData['agent'] = $ticket->agent;
                $updateData['assigner'] = (new TicketService())->onAgentChange($ticket, $assigner);
                if ($prevValue != $ticket->{$propName}) {
                    do_action('fluent_support/agent_assigned_to_ticket', $ticket->agent, $ticket, $assigner, $previousAgentId);
                }
            }

            $message = sprintf(
                /* translators: %s: The name of the property that was updated */
                __('%s has been updated', 'fluent-support'),
                esc_html(str_replace('_', ' ', ucwords((string) $propName)))
            );

            return [
                'message'     => $message,
                'update_data' => $updateData
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * The ticket view's "Closed Ticket" bar names who closed it, so a response that
     * closes the ticket sends the closer, with display fields only.
     *
     * @param \FluentSupport\App\Models\Ticket $ticket
     * @return void
     */
    protected function loadClosedByPerson($ticket)
    {
        if (!$ticket || $ticket->status !== 'closed') {
            return;
        }

        $ticket->load('closed_by_person');
        $this->showPersonDisplayFields($ticket->closed_by_person);
    }

    /**
     * Limit a person in the ticket view to what the thread shows. A customer keeps
     * their email for the "From" line; an agent's email, IP and notes need
     * fst_sensitive_data elsewhere and are not sent.
     *
     * @param \FluentSupport\App\Models\Person|null $person
     * @return void
     */
    protected function showPersonDisplayFields($person)
    {
        if (!$person) {
            return;
        }

        $fields = ['id', 'first_name', 'last_name', 'full_name', 'photo', 'person_type', 'title'];

        if ($person->person_type === 'customer') {
            $fields[] = 'email';
        }

        $person->setVisible($fields);
    }

    /**
     * Replies by anyone else (the customer or another agent) added after the
     * conversation the agent last saw. The admin reply box sends that id so a
     * reply written against an outdated thread is held back; callers that send
     * no id (MCP, API, bulk reply) are never checked.
     *
     * @param Ticket $ticket
     * @param int $lastSeenId
     * @param \FluentSupport\App\Models\Agent $agent
     * @return array
     */
    protected function responsesAddedSince(Ticket $ticket, $lastSeenId, $agent)
    {
        if ($lastSeenId < 0) {
            return [];
        }

        $newer = Conversation::where('ticket_id', $ticket->id)
            ->where('id', '>', $lastSeenId)
            ->where('conversation_type', 'response')
            ->where('person_id', '!=', $agent->id)
            ->with(['person' => function ($query) {
                $query->select(['id', 'first_name', 'last_name', 'person_type']);
            }])
            ->orderBy('id', 'ASC')
            ->limit(10)
            ->get();

        return $newer->map(function ($conversation) {
            $person = $conversation->person;
            return [
                'id'          => (int) $conversation->id,
                'person_name' => $person ? trim($person->first_name . ' ' . $person->last_name) : '',
                'person_type' => $person ? $person->person_type : '',
                'created_at'  => (string) $conversation->created_at,
            ];
        })->all();
    }

    /**
     * The only ticket columns that may be changed through updateTicketProperty.
     * This mirrors exactly what the admin UI edits here (agent, title, product,
     * status and the two priority fields). Ownership, audit, public-identifier
     * and other sensitive columns are intentionally absent and must go through
     * their dedicated workflows.
     *
     * mailbox_id is deliberately NOT listed: moving a ticket between mailboxes
     * has to fire fluent_support/before_move_tickets and
     * fluent_support/tickets_moved, which only MailBoxService::moveTickets()
     * does. Assigning the column here would move the ticket silently, so the
     * mailbox switcher posts to mailboxes/{id}/move_tickets instead.
     *
     * @return array
     */
    protected function updatableTicketProperties()
    {
        return [
            'agent_id',
            'title',
            'product_id',
            'status',
            'priority',
            'client_priority',
        ];
    }

    /**
     * Validate a property update against its allowed values and the
     * capability the UI requires for it.
     *
     * @param Ticket $ticket
     * @param string $propName  Already confirmed to be in the allowlist.
     * @param string $propValue Raw (text-sanitized) value from the request.
     * @return mixed Normalized value ready to assign to the model.
     * @throws \Exception When the value is invalid or the caller lacks permission.
     */
    protected function sanitizeTicketProperty(Ticket $ticket, $propName, $propValue)
    {
        switch ($propName) {
            case 'title':
                $propValue = trim(sanitize_text_field($propValue));
                if ($propValue === '') {
                    throw new \Exception(esc_html__('Ticket title cannot be empty.', 'fluent-support'), 422);
                }
                return $propValue;

            case 'status':
                // The status dropdown in ViewTicket.vue submits the group key from
                // changeable_ticket_statuses and hides empty groups. Match that.
                $allowedStatuses = [];
                foreach (Helper::changeableTicketStatuses() as $statusKey => $statusGroup) {
                    if (!empty($statusGroup)) {
                        $allowedStatuses[] = $statusKey;
                    }
                }

                if (!in_array($propValue, $allowedStatuses, true)) {
                    throw new \Exception(esc_html__('Invalid ticket status.', 'fluent-support'), 422);
                }

                // Closing and reopening need TicketService's side effects and hooks.
                // Use closeTicket() / reOpenTicket().
                if ($propValue === 'closed' || $ticket->status === 'closed') {
                    throw new \Exception(esc_html__('Closing or reopening a ticket must use the dedicated close and re-open actions.', 'fluent-support'), 422);
                }

                return $propValue;

            case 'priority':
                if (!array_key_exists($propValue, Helper::adminTicketPriorities())) {
                    throw new \Exception(esc_html__('Invalid ticket priority.', 'fluent-support'), 422);
                }
                return $propValue;

            case 'client_priority':
                if (!array_key_exists($propValue, Helper::customerTicketPriorities())) {
                    throw new \Exception(esc_html__('Invalid client priority.', 'fluent-support'), 422);
                }
                return $propValue;

            case 'product_id':
                $productId = (int) $propValue;
                if (!$productId || !Product::where('id', $productId)->exists()) {
                    throw new \Exception(esc_html__('Invalid product.', 'fluent-support'), 422);
                }
                return $productId;

            case 'agent_id':
                if (!PermissionManager::currentUserCan('fst_assign_agents')) {
                    throw new \Exception(esc_html__('Permission denied to assign agent', 'fluent-support'), 403);
                }

                $agentId = (int) $propValue;
                $agent = Agent::findOrFail($agentId);
                $restrictedBoxes = (new AgentTicketAccess())->getRestrictedMailboxIds($agent);

                if (in_array((int) $ticket->mailbox_id, $restrictedBoxes, true)) {
                    throw new \Exception(esc_html__('Agent is restricted for this mailbox ticket', 'fluent-support'), 403);
                }
                return $agentId;
        }

        // Unreachable after the allowlist check. Fail closed anyway.
        throw new \Exception(esc_html__('This ticket property cannot be updated.', 'fluent-support'), 403);
    }

    /**
     * @param Request $request
     * @param int $ticket_id
     * @return array
     */
    public function closeTicket(Request $request, $ticket_id)
    {
        try {
            $agent = Helper::getAgentByUserId();
            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $closeSilently = $request->getSafe('close_ticket_silently', 'sanitize_text_field');

            $ticket = (new TicketService())->close($ticket, $agent, '', $closeSilently);
            $this->loadClosedByPerson($ticket);

            return [
                'message' => __('Ticket has been closed', 'fluent-support'),
                'ticket'  => $ticket
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param int $ticket_id
     * @return array
     */
    public function reOpenTicket($ticket_id)
    {
        try {
            $agent = Helper::getAgentByUserId();
            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            return [
                'message' => __('Ticket has been opened again', 'fluent-support'),
                'ticket'  => (new TicketService())->reopen($ticket, $agent)
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param Request $request
     * @return array|string[]|void
     * @throws \Exception
     */
    public function doBulkActions(Request $request)
    {
        try {
            $action = $request->getSafe('bulk_action', 'sanitize_text_field');
            $ticketIds = array_map('intval', (array) $request->get('ticket_ids', null, []));

            if (count($ticketIds) > self::MAX_BULK_TICKETS) {
                throw new \Exception(sprintf(
                    /* translators: %d is the most tickets one bulk action can change */
                    esc_html__('You can change at most %d tickets at a time.', 'fluent-support'),
                    (int) self::MAX_BULK_TICKETS
                ), 422);
            }

            $agent = Helper::getAgentByUserId();
            $query = Ticket::whereIn('id', $ticketIds);

            // Same access rules as ensureCanAccessTicket() on single-ticket routes.
            (new AgentTicketAccess())->applyAccessScope($query, $agent);

            if ($action == 'close_tickets') {
                $tickets = $query->get();
                $tickets->each(function ($ticket) use ($agent) {
                    (new TicketService())->close($ticket, $agent);
                });

                return [
                    'message' => sprintf(
                        /* translators: %d represents the number of closed tickets. */
                        __('%d tickets have been closed.', 'fluent-support'),
                        count($tickets)
                    )
                ];
            } else if ($action == 'delete_tickets') {
                $tickets = $query->get();
                $ticketService = new TicketService();

                foreach ($tickets as $ticket) {
                    $ticketService->deleteTicket($ticket, $agent);
                }

                return [
                    'message' => sprintf(
                        /* translators: %d is the number of tickets that were deleted */
                        __('%d tickets have been deleted', 'fluent-support'),
                        count($tickets)
                    )
                ];
            } else if ($action == 'assign_agent') {
                if (!$request->has('agent_id')) {
                    throw new \Exception(esc_html__('agent_id param is required', 'fluent-support'));
                }

                $assignAgent = Agent::findOrFail($request->getSafe('agent_id', 'intval'));

                $query->where(function ($q) use ($assignAgent) {
                    $q->where('agent_id', '!=', $assignAgent->id)
                        ->orWhereNull('agent_id');
                });

                $tickets = $query->get();
                $assignedCount = 0;
                $skippedCount = 0;

                $restrictedBoxes = (new AgentTicketAccess())->getRestrictedMailboxIds($assignAgent);

                $tickets->each(function ($ticket) use ($assignAgent, $agent, $restrictedBoxes, &$assignedCount, &$skippedCount) {
                    $previousAgentId = (int) $ticket->agent_id;

                    if (!empty($ticket->mailbox_id) && in_array((int) $ticket->mailbox_id, $restrictedBoxes, true)) {
                        $skippedCount++;
                        return;
                    }

                    $ticket->agent_id = $assignAgent->id;
                    $ticket->save();
                    $assignedCount++;

                    do_action('fluent_support/agent_assigned_to_ticket', $assignAgent, $ticket, $agent, $previousAgentId);
                });

                $assignedMessage = sprintf(
                    /* translators: %1$d is the number of tickets assigned, %2$s is the agent's name. */
                    __('%1$d tickets have been assigned to %2$s.', 'fluent-support'),
                    $assignedCount,
                    $assignAgent->full_name
                );

                $skippedMessage = $skippedCount > 0
                    ? sprintf(
                        /* translators: %1$d is the number of skipped tickets due to mailbox restrictions. */
                        __('%1$d tickets were skipped due to mailbox restrictions or already being assigned.', 'fluent-support'),
                        $skippedCount
                    )
                    : '';

                return [
                    'message' => trim($assignedMessage . ' ' . $skippedMessage)
                ];
            } else if ($action == 'assign_agent_group') {
                if (!$request->has('agent_group_id')) {
                    throw new \Exception(esc_html__('agent_group_id param is required', 'fluent-support'));
                }

                $groupId = $request->getSafe('agent_group_id', 'intval');
                $group = AgentGroup::findOrFail($groupId);

                if ($group->agents()->count() === 0) {
                    throw new \Exception(esc_html__('No agents found in this group', 'fluent-support'));
                }

                $tickets = $query->get();
                $assignedCount = 0;
                $skippedCount = 0;
                $currentCounts = [];

                foreach ($tickets as $ticket) {
                    $previousAgentId = (int) $ticket->agent_id;
                    $selectedAgent = $group->getLeastLoadedAgent(
                        $ticket->mailbox_id, $currentCounts
                    );

                    if (!$selectedAgent) {
                        $skippedCount++;
                        continue;
                    }

                    $ticket->agent_id = $selectedAgent->id;
                    $ticket->save();
                    $assignedCount++;
                    $currentCounts[$selectedAgent->id] = ($currentCounts[$selectedAgent->id] ?? 0) + 1;

                    as_enqueue_async_action('fluent_support/async_agent_assigned_to_ticket', [
                        $selectedAgent->id, $ticket->id, $agent->id, $previousAgentId
                    ], 'fluent-support');
                }

                return [
                    'message' => sprintf(
                        /* translators: %1$d is tickets assigned, %2$d is tickets skipped. */
                        __('%1$d tickets assigned via agent group. %2$d skipped.', 'fluent-support'),
                        $assignedCount,
                        $skippedCount
                    )
                ];
            } else if ($action == 'assign_tags') {
                $tagIds = $request->get('tag_ids', null);
                if (!is_array($tagIds)) {
                    $tagIds = [];
                }
                $tags = array_filter(array_map('absint', $tagIds));

                $query->get()->each(function ($ticket) use ($tags) {
                    $ticket->applyTags($tags);
                });

                return [
                    'message' => __('Selected tags has been added to tickets', 'fluent-support')
                ];
            } else if ($action == 'remove_tags') {
                $tagIds = $request->get('tag_ids', null);
                $tags = array_filter(array_map('absint', is_array($tagIds) ? $tagIds : []));

                if (!$tags) {
                    throw new \Exception(esc_html__('Please select tags to remove', 'fluent-support'), 422);
                }

                $query->get()->each(function ($ticket) use ($tags) {
                    $ticket->detachTags($tags);
                });

                return [
                    'message' => __('Selected tags have been removed from the tickets', 'fluent-support')
                ];
            } else if ($action == 'change_priority') {
                $priority = $request->getSafe('priority', 'sanitize_text_field');

                if (!array_key_exists($priority, Helper::adminTicketPriorities())) {
                    throw new \Exception(esc_html__('Invalid ticket priority.', 'fluent-support'), 422);
                }

                return [
                    'message' => sprintf(
                        /* translators: %d is the number of tickets whose priority changed */
                        __('Priority changed on %d tickets.', 'fluent-support'),
                        $this->bulkSetProperty($query, 'priority', $priority)
                    )
                ];
            } else if ($action == 'change_product') {
                $productId = $request->getSafe('product_id', 'intval');

                if (!$productId || !Product::where('id', $productId)->exists()) {
                    throw new \Exception(esc_html__('Invalid product.', 'fluent-support'), 422);
                }

                return [
                    'message' => sprintf(
                        /* translators: %d is the number of tickets whose product changed */
                        __('Product changed on %d tickets.', 'fluent-support'),
                        $this->bulkSetProperty($query, 'product_id', $productId)
                    )
                ];
            } else if ($action == 'reopen_tickets') {
                // Only closed tickets reopen; the rest are left as they are.
                $tickets = $query->where('status', 'closed')->get();
                $ticketService = new TicketService();

                foreach ($tickets as $ticket) {
                    $ticketService->reopen($ticket, $agent);
                }

                return [
                    'message' => sprintf(
                        /* translators: %d is the number of tickets reopened */
                        __('%d tickets have been reopened.', 'fluent-support'),
                        count($tickets)
                    )
                ];
            }

            throw new \Exception(esc_html__('Sorry no action found as available', 'fluent-support'));
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * Set one column on every ticket the bulk query matches, skipping tickets
     * that already have the value.
     *
     * @param \FluentSupport\Framework\Database\Orm\Builder $query
     * @param string $column
     * @param mixed $value
     * @return int Number of tickets changed.
     */
    protected function bulkSetProperty($query, $column, $value)
    {
        $changed = 0;

        /** @var Ticket $ticket */
        foreach ($query->get() as $ticket) {
            if ($ticket->{$column} == $value) {
                continue;
            }
            $ticket->{$column} = $value;
            $ticket->save();
            $changed++;
        }

        return $changed;
    }

    /**
     * @param int $ticket_id
     * @return array
     */
    public function deleteTicket($ticket_id)
    {
        try {
            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            (new TicketService())->deleteTicket($ticket);

            return [
                'message' => __('Ticket has been deleted successfully', 'fluent-support')
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param Request $request
     * @return array
     * @throws \Exception
     */
    public function doBulkReplies(Request $request)
    {
        try {
            $requestData = $request->all();
            $data = [];
            foreach ($requestData as $key => $value) {
                if (is_array($value)) {
                    if ($key === 'ticket_ids') {
                        $data[$key] = array_map('intval', $value);
                    } elseif ($key === 'content') {
                        $data[$key] = wp_kses_post(Helper::decodeNonMarkupEntities($value));
                    } else {
                        $data[$key] = map_deep($value, 'sanitize_text_field');
                    }
                } else {
                    $data[$key] = sanitize_text_field($value);
                }
            }

            $this->validate($data, [
                'content'    => 'required',
                'ticket_ids' => 'required|array'
            ]);

            $agent = Helper::getAgentByUserId();
            $ticketIds = array_filter($data['ticket_ids'], 'absint');

            $query = Ticket::whereIn('id', $ticketIds)->where('status', '!=', 'closed');

            (new AgentTicketAccess())->applyAccessScope($query, $agent);

            $tickets = $query->get();

            if ($tickets->isEmpty()) {
                throw new \Exception(esc_html__('Sorry no tickets found based on your filter and bulk actions', 'fluent-support'));
            }

            $responseData = [
                'content'           => wp_kses_post(Helper::decodeNonMarkupEntities(Arr::get($data, 'content', ''))),
                'conversation_type' => 'response',
                'close_ticket'      => Arr::get($data, 'close_ticket'),
            ];

            $attachmentHashes = Arr::get($data, 'attachments', []);
            $attachments = false;
            if ($attachmentHashes) {
                // Only this agent's pending uploads (not rows waiting for the delete job).
                $attachments = Attachment::whereNull('ticket_id')
                    ->where('status', 'in-active')
                    ->where('person_id', $agent->id)
                    ->orderBy('id', 'asc')
                    ->whereIn('file_hash', $attachmentHashes)
                    ->get();
            }

            $responseService = new ResponseService();

            foreach ($tickets as $ticket) {
                if ($attachments) {
                    $responseData['attachments'] = [];
                    $attachmentRecords = [];
                    foreach ($attachments as $attachment) {
                        $fileHash = bin2hex(random_bytes(16));
                        // Raw insert: settings (local_temp_path, remote keys) must be serialized here.
                        $attachmentRecords[] = [
                            'ticket_id'  => $ticket->id,
                            'person_id'  => $attachment->person_id,
                            'file_type'  => $attachment->file_type,
                            'file_path'  => $attachment->file_path,
                            'full_url'   => $attachment->full_url,
                            'title'      => $attachment->title,
                            'driver'     => $attachment->driver,
                            'file_size'  => $attachment->file_size,
                            'status'     => $attachment->status,
                            'file_hash'  => $fileHash,
                            'settings'   => maybe_serialize($attachment->settings),
                        ];
                        $responseData['attachments'][] = $fileHash;
                    }
                    if ($attachmentRecords) {
                        Attachment::insert($attachmentRecords);
                    }
                }

                $responseService->createResponse($responseData, $agent, $ticket);
            }

            return [
                'message' => __('Response has been added to the selected tickets', 'fluent-support')
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param int $ticket_id
     * @param int $response_id
     * @return array
     */
    public function deleteResponse($ticket_id, $response_id)
    {
        try {
            $ticket = Ticket::findOrFail($ticket_id);

            if (in_array($ticket->mailbox_id, PermissionManager::getRestrictedMailboxIds())) {
                throw new \Exception(esc_html__('Ticket cannot be fetched due to restricted mailbox', 'fluent-support'), 403);
            }

            $this->ensureCanAccessTicket($ticket);

            // Being assigned to the ticket isn't enough to delete a response.
            if (!PermissionManager::currentUserCan('fst_delete_tickets')) {
                throw new \Exception(
                    esc_html__('Sorry, you do not have permission to delete this response.', 'fluent-support')
                );
            }

            $response = Conversation::where('id', $response_id)
                ->where('ticket_id', $ticket_id)
                ->firstOrFail();

            $response->delete();
            $response->ccinfo()->delete();

            return [
                'message' => __('Selected response has been deleted', 'fluent-support')
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param TicketResponseRequest $request
     * @param int $ticket_id
     * @param int $response_id
     * @return array
     * @throws \Exception
     */
    public function updateResponse(TicketResponseRequest $request, $ticket_id, $response_id)
    {
        try {
            $ticket = Ticket::findOrFail($ticket_id);

            if (in_array($ticket->mailbox_id, PermissionManager::getRestrictedMailboxIds())) {
                throw new \Exception(esc_html__('Ticket cannot be fetched due to restricted mailbox', 'fluent-support'), 403);
            }

            $this->ensureCanAccessTicket($ticket);

            $response = Conversation::where('id', $response_id)
                ->where('ticket_id', $ticket_id)
                ->with('person')
                ->firstOrFail();
            $agent = Helper::getAgentByUserId();

            $editableTypes = ['response', 'draft_response', 'note', 'internal_info'];
            // System activity ("Ticket has been closed") is a record, not text to reword. Older MCP
            // versions saved notes as internal_info with source 'mcp'; those stay editable.
            $isSystemActivity = $response->conversation_type === 'internal_info' && $response->source !== 'mcp';
            if (!in_array($response->conversation_type, $editableTypes, true) || $isSystemActivity) {
                throw new \Exception(
                    esc_html__('This response type cannot be edited.', 'fluent-support')
                );
            }

            // Customer replies also use the 'response' type.
            if ($response->person && $response->person->person_type !== 'agent') {
                throw new \Exception(
                    esc_html__('Sorry, you do not have permission to update this response.', 'fluent-support')
                );
            }

            $isDraft = $response->conversation_type == 'draft_response';
            $isAuthor = (int) $response->person_id === (int) $agent->id;
            $canApproveDraft = PermissionManager::currentUserCan('fst_approve_draft_reply');

            if ($isDraft && !$isAuthor) {
                if (!$canApproveDraft) {
                    throw new \Exception(
                        esc_html__('Sorry, You do not have permission to approve this draft response', 'fluent-support')
                    );
                }
            } elseif (!$isAuthor && !PermissionManager::currentUserCan('fst_manage_other_tickets')) {
                throw new \Exception(
                    esc_html__('Sorry, you do not have permission to update this response.', 'fluent-support')
                );
            }

            // Input is already unslashed. Unslashing again strips real backslashes.
            $content = wp_kses_post(Helper::decodeNonMarkupEntities($request->get('content')));
            $response->content = $content;

            if ($isDraft && !$isAuthor && $canApproveDraft) {
                $response = $this->approveDraftConversation($ticket, $response, $agent, $content);
            } else {
                $response->save();
            }

            if ($response->relationLoaded('person')) {
                $this->showPersonDisplayFields($response->person);
            }

            return [
                'message'  => __('Selected response has been updated', 'fluent-support'),
                'response' => $response
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    public function approveDraftResponse(TicketResponseRequest $request, $ticket_id, $response_id)
    {
        try {
            if (!PermissionManager::currentUserCan('fst_approve_draft_reply')) {
                throw new \Exception(
                    esc_html__('You do not have permission to approve draft responses.', 'fluent-support')
                );
            }

            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $response = Conversation::where('id', $response_id)
                ->where('ticket_id', $ticket_id)
                ->where('conversation_type', 'draft_response')
                ->firstOrFail();

            $person = Helper::getAgentByUserId();

            $response = $this->approveDraftConversation(
                $ticket,
                $response,
                $person,
                wp_kses_post(Helper::decodeNonMarkupEntities($request->get('content')))
            );

            if ($response->relationLoaded('person')) {
                $this->showPersonDisplayFields($response->person);
            }

            return [
                'message'  => __('Draft response has been successfully approved.', 'fluent-support'),
                'response' => $response,
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    protected function approveDraftConversation($ticket, $response, $person, $content)
    {
        return (new ResponseService())->publishDraft($ticket, $response, $person, $content);
    }

    /**
     * Agents currently viewing the ticket.
     *
     * @param Request $request
     * @param int $ticket_id
     * @return array
     */
    public function getLiveActivity(Request $request, $ticket_id)
    {
        try {
            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $agent = Helper::getAgentByUserId();

            return [
                'live_activity' => TicketHelper::getActivity($ticket_id, $agent->id)
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * Remove the current agent from the ticket's live activity.
     *
     * @param Request $request
     * @param int $ticket_id
     * @return array
     */
    public function removeLiveActivity(Request $request, $ticket_id)
    {
        try {
            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $agent = Helper::getAgentByUserId();

            return [
                'result'   => TicketHelper::removeFromActivities($ticket_id, $agent->id),
                'agent_id' => $agent->id
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param Request $request
     * @param int $ticket_id
     * @return array
     */
    public function addTag(Request $request, $ticket_id)
    {
        try {
            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $ticket->applyTags($request->getSafe('tag_id', 'intval'));

            return [
                'message' => __('Tag has been added to this ticket', 'fluent-support'),
                'tags'    => $ticket->tags
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * Remove one tag from the ticket.
     *
     * @param int $ticket_id
     * @param int $tag_id
     * @return array
     */
    public function detachTag($ticket_id, $tag_id)
    {
        try {
            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            $ticket->detachTags($tag_id);

            return [
                'message' => __('Tag has been removed from this ticket', 'fluent-support'),
                'tags'    => $ticket->tags
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param Request $request
     * @param int $ticket_id
     * @return array
     */
    public function changeTicketCustomer(Request $request, $ticket_id)
    {
        $ticketId = (int) $ticket_id;
        $newCustomerId = $request->getSafe('customer', 'intval');

        if (!$newCustomerId) {
            return $this->sendError(__('Invalid customer selected.', 'fluent-support'));
        }

        // The ticket would expose the new customer's profile data, so this
        // needs the same capability as the customer routes.
        if (!PermissionManager::currentUserCan('fst_sensitive_data')) {
            return $this->sendError(__('You do not have permission to change the ticket customer.', 'fluent-support'));
        }

        try {
            $ticket = Ticket::findOrFail($ticketId);

            $this->ensureCanAccessTicket($ticket);

            $targetCustomer = Customer::where('id', $newCustomerId)
                ->where('person_type', 'customer')
                ->first();

            if (!$targetCustomer) {
                return $this->sendError(__('Invalid customer selected.', 'fluent-support'));
            }

            if ($ticket->customer_id == $newCustomerId) {
                return $this->sendError(__('Customer already assigned to this ticket.', 'fluent-support'));
            }

            $ticket->customer_id = $newCustomerId;
            $ticket->save();

            return ['message' => __('Customer has been updated', 'fluent-support')];

        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param Request $request
     * @param int $ticket_id
     * @return array|array[]
     */
    public function getTicketCustomData(Request $request, $ticket_id)
    {
        if (!defined('FLUENTSUPPORTPRO')) {
            return [
                'custom_data'     => [],
                'rendered_fields' => []
            ];
        }

        try {
            $ticket = Ticket::findOrFail($ticket_id);

            $this->ensureCanAccessTicket($ticket);

            return [
                'custom_data'     => (object)$ticket->customData(),
                'rendered_fields' => \FluentSupportPro\App\Services\CustomFieldsService::getRenderedPublicFields($ticket->customer, 'admin')
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param Request $request
     * @param FluentCRMServices $fluentCRMServices
     * @return array
     */
    public function syncFluentCrmTags(Request $request, FluentCRMServices $fluentCRMServices)
    {
        $data = [
            'contact_id' => $request->getSafe('contact_id', 'intval'),
            'tags'       => $request->get('tags', null)
        ];

        if (is_array($data['tags'])) {
            $data['tags'] = array_map('intval', $data['tags']);
        }

        try {
            return $fluentCRMServices->syncCrmTags($data);
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param Request $request
     * @param FluentCRMServices $fluentCRMServices
     * @return array
     */

    public function syncFluentCrmLists(Request $request, FluentCRMServices $fluentCRMServices)
    {
        $data = [
            'contact_id' => $request->getSafe('contact_id', 'intval'),
            'lists'      => $request->get('lists', null, [])
        ];

        if (is_array($data['lists'])) {
            $data['lists'] = array_map('intval', $data['lists']);
        }

        try {
            return $fluentCRMServices->syncCrmLists($data);
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    /**
     * @param Request $request
     * @return array
     */
    public function getTicketEssentials(Request $request)
    {
        $type = $request->getSafe('type', 'sanitize_text_field');

        return TicketHelper::getTicketEssentials($type);
    }

    public function fetchLabelSearch()
    {
        try {
            $agent_id = get_current_user_id();
            return TicketHelper::getLabelSearch($agent_id);
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    public function storeOrUpdateLabelSearch(Request $request)
    {
        try {
            $agent_id = get_current_user_id();
            $searchData = $request->get('query', null, []);
            if (is_array($searchData)) {
                $searchData = map_deep($searchData, 'sanitize_text_field');
            }
            $filterType = Arr::get($searchData, 'filter_type', '');
            if ($filterType == 'advanced') {
                return TicketHelper::saveSearchLabel($agent_id, $searchData, $filterType);
            }

            return [
                'message' => __('Invalid filter type.', 'fluent-support'),
            ];

        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }

    public function deleteLabelSearch(Request $request, $search_id)
    {
        try {
            $agent_id = get_current_user_id();
            return TicketHelper::deleteSavedSearch($search_id);
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e)
            ]);
        }
    }
}
