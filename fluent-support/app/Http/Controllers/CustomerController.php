<?php

namespace FluentSupport\App\Http\Controllers;

use FluentCrm\App\Models\Subscriber;
use FluentSupport\App\Models\Agent;
use FluentSupport\App\Models\Customer;
use FluentSupport\App\Modules\PermissionManager;
use FluentSupport\Framework\Http\Request\Request;
use FluentSupport\App\Services\AvatarUploder;
use FluentSupport\App\Services\CustomerSearch;
use FluentSupport\App\Services\Helper;
use FluentSupport\Framework\Support\Arr;

/**
 * Customer endpoints.
 */
class CustomerController extends Controller
{
    /**
     * Each id cascades into tickets, conversations and attachments, so the batch is capped.
     */
    const BULK_DELETE_LIMIT = 100;

    /**
     * @param Request $request
     * @param Customer $customer
     * @return array
     */
    public function index(Request $request, Customer $customer)
    {
        // sort_by/sort_type, not order_by/order_type: the customer picker sends those and expects the default order.
        $args = [
            'sort_by'          => $request->getSafe('sort_by', 'sanitize_key'),
            'sort_type'        => strtoupper((string) $request->getSafe('sort_type', 'sanitize_key')),
            'has_open_tickets' => $request->getSafe('has_open_tickets', 'sanitize_key') === 'yes',
            // The ticket "change customer" picker relies on the import; the customers table opts out.
            'import_contacts'  => $request->getSafe('import_contacts', 'sanitize_key') !== 'no',
            // The customers table reads CustomerSearch syntax (city:berlin, tickets:>2); the picker keeps plain search.
            'smart_search'     => $request->getSafe('smart_search', 'sanitize_key') === 'yes',
        ];

        $search = $request->getSafe('search', 'sanitize_text_field');

        $data = [
            'customers' => $customer->getCustomers($search, $request->getSafe('status', 'sanitize_text_field'), $args),
        ];

        if ($args['smart_search']) {
            $ranked = $args['sort_by'] === 'relevance' && CustomerSearch::isRankable($search);
            $data['search_meta'] = CustomerSearch::describe($search, $ranked);
        }

        return $data;
    }

    /**
     * Block or unblock several customers.
     *
     * @param Request $request
     * @param Customer $customer
     * @return array
     */
    public function bulkUpdateStatus(Request $request, Customer $customer)
    {
        $status = $request->getSafe('status', 'sanitize_key');

        if (!in_array($status, ['active', 'inactive'], true)) {
            return $this->sendError([
                'message' => __('Invalid customer status.', 'fluent-support')
            ], 422);
        }

        $customerIds = $request->get('customer_ids', []);
        $customerIds = is_array($customerIds) ? array_map('intval', $customerIds) : [];
        $customerIds = array_values(array_unique(array_filter($customerIds, function ($id) {
            return $id > 0;
        })));

        $this->validate(['customer_ids' => $customerIds], [
            'customer_ids'   => 'required|array|min:1|max:' . self::BULK_DELETE_LIMIT,
            'customer_ids.*' => 'required|integer|exists:fs_persons,id'
        ]);

        $updated = $customer->bulkUpdateCustomerStatus($customerIds, $status);

        return [
            /* translators: %d: number of customers */
            'message' => sprintf(_n('%d customer updated', '%d customers updated', $updated, 'fluent-support'), $updated),
            'updated' => $updated,
        ];
    }

    public function customerField (Request $request,Customer $customer, $customer_id) {

        $userID = $request->getSafe('user_id', 'intval');
        return[
            'customerField' => $customer->getCustomerField($customer_id,$userID)
        ];
    }


    /**
     * `with` can add widgets, tickets and FluentCRM data.
     *
     * @param Request $request
     * @param Customer $customer
     * @param int $customer_id
     * @return array
     */
    public function getCustomer(Request $request, Customer $customer, $customer_id)
    {
        $with = $request->get('with', null);
        $with = is_array($with) ? array_map('sanitize_key', $with) : [];

        return $customer->getCustomer($customer_id, $with);
    }

    /**
     * @param Request $request
     * @param Customer $customer
     * @return array
     * @throws \FluentSupport\Framework\Validator\ValidationException
     */
    public function create(Request $request, Customer $customer)
    {
        // The WordPress user is linked through the email only, so a client user_id could
        // otherwise make the new record another account's portal identity.
        if ($request->get('user_id')) {
            return $this->sendError([
                'message' => __('user_id is not accepted when creating a customer. The WordPress user is linked by the customer email.', 'fluent-support')
            ], 422);
        }

        $fields = [
            'id' => 'intval',
            'customer_id' => 'intval',
            'avatar' => 'esc_url_raw',
            'person_type' => 'sanitize_text_field',
            'hash' => 'sanitize_text_field',
            'description' => 'sanitize_text_field',
            'photo' => 'esc_url_raw',
            'email' => 'sanitize_email',
            'first_name' => 'sanitize_text_field',
            'last_name' => 'sanitize_text_field',
            'title' => 'sanitize_text_field',
            'remote_uid' => 'sanitize_text_field',
            'status' => 'sanitize_text_field',
            'address_line_1' => 'sanitize_textarea_field',
            'address_line_2' => 'sanitize_textarea_field',
            'city' => 'sanitize_text_field',
            'state' => 'sanitize_text_field',
            'zip' => 'sanitize_text_field',
            'country' => 'sanitize_text_field',
            'note' => 'sanitize_textarea_field',
            'ip_address' => 'sanitize_text_field',
            'last_ip_address' => 'sanitize_text_field',
        ];

        $data = $this->sanitizeRequestData($request, $fields);

        $data = $this->validate($data, [
            'email' => 'required|email|unique:fs_persons',
            'first_name' => 'required',
            'last_name' => 'nullable|string',
            'title' => 'nullable|string',
            'remote_uid' => 'nullable|string',
            'status' => 'nullable|string',
            'address_line_1' => 'nullable|string',
            'address_line_2' => 'nullable|string',
            'city' => 'nullable|string',
            'state' => 'nullable|string',
            'zip' => 'nullable|string',
            'country' => 'nullable|string',
            'note' => 'nullable|string',
            'ip_address' => 'nullable|string',
            'last_ip_address' => 'nullable|string',
        ]);

        return [
            'message'  => __('Customer has been added', 'fluent-support'),
            'customer' => $customer->createCustomer($data)
        ];
    }

    /**
     * @param Request $request
     * @param Customer $customer
     * @param int $customer_id
     * @return array
     * @throws \FluentSupport\Framework\Validator\ValidationException
     */
    public function update(Request $request, Customer $customer, $customer_id)
    {
        $fields = [
            'id' => 'intval',
            'customer_id' => 'intval',
            'avatar' => 'esc_url_raw',
            'person_type' => 'sanitize_text_field',
            'hash' => 'sanitize_text_field',
            'description' => 'sanitize_text_field',
            'photo' => 'esc_url_raw',
            'email' => 'sanitize_email',
            'first_name' => 'sanitize_text_field',
            'last_name' => 'sanitize_text_field',
            'title' => 'sanitize_text_field',
            'user_id' => 'intval',
            'remote_uid' => 'sanitize_text_field',
            'status' => 'sanitize_text_field',
            'address_line_1' => 'sanitize_textarea_field',
            'address_line_2' => 'sanitize_textarea_field',
            'city' => 'sanitize_text_field',
            'state' => 'sanitize_text_field',
            'zip' => 'sanitize_text_field',
            'country' => 'sanitize_text_field',
            'note' => 'sanitize_textarea_field',
            'ip_address' => 'sanitize_text_field',
            'last_ip_address' => 'sanitize_text_field',
        ];

        $data = $this->sanitizeRequestData($request, $fields);

        $data = $this->validate($data, [
            'email'      => 'required|email',
            'first_name' => 'required',
            'last_name' => 'nullable|string',
            'title' => 'nullable|string',
            'user_id' => 'nullable|integer',
            'remote_uid' => 'nullable|string',
            'status' => 'nullable|string',
            'address_line_1' => 'nullable|string',
            'address_line_2' => 'nullable|string',
            'city' => 'nullable|string',
            'state' => 'nullable|string',
            'zip' => 'nullable|string',
            'country' => 'nullable|string',
            'note' => 'nullable|string',
            'ip_address' => 'nullable|string',
            'last_ip_address' => 'nullable|string',
        ]);

        try {
            return [
                'message'  => __('Customer has been updated', 'fluent-support'),
                'customer' => $customer->updateCustomer($customer_id, $data)
            ];
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e),
                'errors'  => [
                    'email' => [
                        'unique' => __('Email address has been assigned to other customer', 'fluent-support'),
                    ]
                ]
            ], 423);
        }
    }

    /**
     * Also deletes the customer's tickets.
     *
     * @param Request $request
     * @param Customer $customer
     * @param int $customer_id
     * @return array
     */
    public function delete(Request $request, Customer $customer, $customer_id)
    {
        return $customer->deleteCustomer($customer_id);
    }

    /**
     * Also deletes the customers' tickets.
     *
     * @param Request $request
     * @param Customer $customer
     * @return array
     */
    public function bulkDelete(Request $request, Customer $customer)
    {
        $customerIds = $request->get('customer_ids', []);
        $customerIds = is_array($customerIds) ? array_map('intval', $customerIds) : [];

        $customerIds = array_filter($customerIds, function ($id) {
            return $id > 0;
        });

        $customerIds = array_values(array_unique($customerIds));

        $this->validate(['customer_ids' => $customerIds], [
            'customer_ids' => 'required|array|min:1|max:' . self::BULK_DELETE_LIMIT,
            'customer_ids.*' => 'required|integer|exists:fs_persons,id'
        ]);

        return $customer->bulkDeleteCustomers($customerIds);
    }

    /**
     * @param Request $request
     * @param AvatarUploder $avatarUploder
     * @return array
     */
    public function addOrUpdateProfileImage(Request $request, AvatarUploder $avatarUploder)
    {
        try {
            return $avatarUploder->addOrUpdateProfileImage($request->files(), $request->getSafe('customer_id', 'intval'), 'customer');
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => Helper::getSafeErrorMessage($e),
            ],
            $e->getCode()
        );
        }
    }

    /**
     * No Customer type-hint: route-model binding runs before the policy, which would
     * let unauthenticated callers probe customer IDs. Resolve after auth.
     *
     * @param int|string $customer
     * @return array
     */
    public function resetAvatar($customer)
    {
        try {
            $customer = Customer::findOrFail((int) $customer);
            $customer->restoreAvatar();

            return [
                'message' => __('Customer avatar reset to gravatar default', 'fluent-support'),
            ];
        } catch (\Exception $e) {
            return [
                'message' => Helper::getSafeErrorMessage($e)
            ];
        }
    }

    public function searchContact(Request $request)
    {
        $search = trim($request->getSafe('search', 'sanitize_text_field'));

        // '*' is a WP_User_Query wildcard that survives sanitize_text_field.
        // A lone '*' would list every user.
        $search = trim(str_replace('*', '', $search));

        if (!$search) {
            return $this->sendError([
                'message' => __('Please provide search string', 'fluent-support')
            ]);
        }

        $isEmail = is_email($search);

        /*
         * Whether the agent may search contacts by partial name or email. Browsing the
         * customer list needs the same permission as the Customers menu; without it an
         * agent finds a customer by their full email address only.
         *
         * @since 2.4.7
         * @param bool $allowed
         */
        $canBrowse = apply_filters(
            'fluent_support/contact_search_partial_allowed',
            PermissionManager::currentUserCan('fst_sensitive_data')
        );

        if (!$isEmail && !$canBrowse) {
            return $this->sendError([
                'message' => __('Enter the customer\'s full email address to find them.', 'fluent-support')
            ]);
        }

        // Stops walking the list one letter at a time. Emails match exactly, so no minimum.
        if (!$isEmail && mb_strlen($search) < 3) {
            return $this->sendError([
                'message' => __('Please provide at least 3 characters to search', 'fluent-support')
            ]);
        }

        if (Helper::hitRateLimit('fs_contact_search_' . get_current_user_id(), 60, 5 * MINUTE_IN_SECONDS)) {
            return $this->sendError([
                'message' => __('Too many contact searches. Please try again in a few minutes.', 'fluent-support')
            ], 429);
        }

        // Escape LIKE wildcards rather than strip them: '_' is valid in emails.
        global $wpdb;
        $likeSearch = $wpdb->esc_like($search);

        // Customers first, then FluentCRM contacts, then WP users.
        if ($isEmail) {
            $customers = Customer::select(['first_name', 'last_name', 'email', 'id', 'user_id'])
                ->where('email', $search)
                ->get();
        } else {
            $customers = Customer::select(['first_name', 'last_name', 'email', 'id', 'user_id'])
                ->searchBy($likeSearch)
                ->limit(10)
                ->get();
        }

        if (!$customers->isEmpty()) {
            return [
                'type'     => 'search_result',
                'provider' => 'fluent_support',
                'data'     => $customers,
                'is_email' => $isEmail,
                'search' => $search
            ];
        }

        if (defined('FLUENTCRM')) {

            if ($isEmail) {
                $contacts = \FluentCrm\App\Models\Subscriber::where('email', $search)
                    ->select(['first_name', 'last_name', 'email', 'id', 'user_id'])
                    ->get();
            } else {

                $contacts = \FluentCrm\App\Models\Subscriber::searchBy($likeSearch)
                     ->select(['first_name', 'last_name', 'email', 'id', 'user_id'])
                    ->limit(10)
                    ->get();
            }

            // Support staff are never offered, same as the WP user lookup below.
            $contacts = $contacts->filter(function ($contact) {
                return !Helper::isSupportStaffEmail($contact->email);
            })->values();

            if (!$contacts->isEmpty()) {
                return [
                    'type'     => 'search_result',
                    'provider' => 'fluent_crm',
                    'data'     => $contacts,
                    'is_email' => $isEmail
                ];
            }
        }

        // A ticket contact is a customer: support staff and administrators are never offered.
        $staffUserIds = Agent::whereNotNull('user_id')->pluck('user_id')->toArray();

        $user_query = new \WP_User_Query([
            'search'  => $search,
            'number'  => 10,
            'exclude' => array_map('intval', $staffUserIds),
        ]);

        $users = array_filter($user_query->get_results(), function ($user) {
            return !user_can($user, 'manage_options');
        });

        if ($users) {
            $formattedUsers = [];

            foreach ($users as $user) {
                $formattedUsers[] = [
                    'id'         => $user->ID,
                    'first_name' => $user->first_name,
                    'last_name'  => $user->last_name,
                    'user_id'    => $user->ID,
                    'email'      => $user->user_email
                ];
            }

            return [
                'type'     => 'search_result',
                'provider' => 'wp_users',
                'data'     => $formattedUsers,
                'is_email' => $isEmail
            ];
        }

        return [
            'type'     => 'none',
            'provider' => 'none',
            'data'     => [],
            'is_email' => $isEmail
        ];

    }

    /**
     * Known fields use their mapped sanitizer. Any other keys (e.g. added by hooks)
     * get sanitize_text_field.
     *
     * @param Request $request
     * @param array $fieldsMap associative array field => sanitizer callable name
     * @return array
     */
    private function sanitizeRequestData(Request $request, array $fieldsMap)
    {
        $sanitized = [];

        foreach ($fieldsMap as $field => $sanitizer) {
            $sanitized[$field] = $request->getSafe($field, $sanitizer);
        }

        $raw = $request->get();
        foreach ($raw as $key => $value) {
            if (array_key_exists($key, $sanitized)) {
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = array_map('sanitize_text_field', $value);
            } else {
                $sanitized[$key] = is_string($value) ? sanitize_text_field($value) : $value;
            }
        }

        return $sanitized;
    }
}
