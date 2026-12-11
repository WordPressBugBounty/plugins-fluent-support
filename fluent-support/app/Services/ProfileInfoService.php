<?php

namespace FluentSupport\App\Services;

use FluentSupport\App\Models\Activity;
use FluentSupport\App\Models\Customer;
use FluentSupport\App\Models\Ticket;
use FluentSupport\App\Modules\PermissionManager;

class ProfileInfoService
{
    /**
     * @param object|array $customer
     * @param array $context See widgetContext().
     * @return array
     */
    public static function getProfileExtraWidgets($customer, $context = [])
    {
        $widgets = [];
        /*
         * Filter customer profile widgets
         *
         * Integrations should build only what $context asks for:
         *   - format 'html' (agent UI): stats / sections (preferred) or body_html, no 'mcp' key.
         *   - format 'mcp' (AI agents via MCP): an 'mcp' array of plain data, no body_html.
         *     body_html still works; it is converted to Markdown.
         *   - keys: when set, only these widget keys are wanted. Skip the queries for any other.
         * Use ProfileInfoService::wantsWidget() and isMcpWidgetRequest() to check.
         *
         * Structured widgets are drawn by the sidebar as badges, tiles, rows and lists,
         * all as plain text. Every key is optional. Dates are ISO 8601 and shown
         * relative ("9 months ago"); URLs must be absolute http(s):
         *
         *   $widgets['my_shop'] = [
         *       'title'    => 'My Shop',
         *       'icon'     => 'ShoppingBag', // see WIDGET_ICONS in _StructuredWidget.vue
         *       'badges'   => [['text' => 'Subscribed', 'type' => 'success']], // success|warning|danger|info|primary
         *       'stats_style' => 'summary', // optional: first stat as a hero figure, the rest on one line
         *       'stats'    => [ // tiles, two per row (or the summary above)
         *           ['label' => 'Lifetime Value', 'value' => '$748.00', 'url' => '...'],
         *           ['label' => 'Last Order', 'value' => '2026-01-09T08:30:00+00:00', 'type' => 'date'],
         *       ],
         *       'facts'    => [ // compact label / value rows
         *           ['label' => 'Location', 'value' => 'Berlin, Germany'],
         *       ],
         *       'sections' => [
         *           ['label' => 'Recent Purchases', 'items' => [
         *               ['title' => 'Pro Plan', 'subtitle' => '5 Sites', 'detail' => '3 renewals', 'url' => '...',
         *                'meta' => '2026-01-09T08:30:00+00:00', 'meta_type' => 'date',
         *                'subtitle_meta' => '2026-01-09T08:30:00+00:00', 'subtitle_meta_type' => 'date', // right of the subtitle, absolute date
         *                'reference' => ['text' => '#WPMN-254380', 'url' => '...'],    // invoice / order reference, before the badge
         *                'badge' => ['text' => 'active', 'type' => 'success'],
         *                'info' => 'Next renewal Oct 27, 2026',   // tooltip shown when the item is hovered
         *                'refunded' => true,                       // strikes the price through; pair with a danger badge
         *                'related' => []],                       // orders folded under this one (renewals): title, meta, subtitle, subtitle_meta, reference, badge
         *           ]],
         *           ['label' => 'Tags', 'tags' => ['VIP', 'Agency']],
         *       ],
         *       'links'    => [['label' => 'View in My Shop', 'url' => '...']],
         *   ];
         *
         * @since v1.0.0
         * @since v2.4.1 $context, structured widgets
         * @param array $widgets
         * @param object|array  $customer
         * @param array $context ['format' => 'html'|'mcp', 'keys' => string[]|null]
         *
         * @return array
         */
        $widgets = apply_filters('fluent_support/customer_extra_widgets', $widgets, $customer, self::widgetContext($context));
        return $widgets;
    }

    /**
     * Normalized context for fluent_support/customer_extra_widgets.
     *
     * @param array $context
     * @return array ['format' => 'html'|'mcp', 'keys' => string[]|null]
     */
    public static function widgetContext($context = [])
    {
        $format = isset($context['format']) && $context['format'] === 'mcp' ? 'mcp' : 'html';
        $keys   = isset($context['keys']) && is_array($context['keys'])
            ? array_values(array_map('strval', $context['keys']))
            : null;

        return ['format' => $format, 'keys' => $keys];
    }

    /**
     * Whether the caller wants this widget. Call it before running the widget's queries.
     *
     * @param array $context The filter's third argument.
     * @param string $key Widget key, e.g. 'woo_purchases'.
     * @return bool
     */
    public static function wantsWidget($context, $key)
    {
        return !is_array($context) || empty($context['keys']) || in_array((string) $key, $context['keys'], true);
    }

    /**
     * Whether the caller wants structured 'mcp' data instead of body_html.
     *
     * @param array $context The filter's third argument.
     * @return bool
     */
    public static function isMcpWidgetRequest($context)
    {
        return is_array($context) && isset($context['format']) && $context['format'] === 'mcp';
    }

    // Hooked to 'profile_update'.
    public function onWPProfileUpdate($userId, $userOldData, $userUpdatedData)
    {
        if (!$userId || !is_array($userUpdatedData)) {
            return false;
        }

        // A self-service change nobody checked marks the email unverified, which
        // closes the customer portal until the account proves it
        // (EmailClaimService). WordPress's own confirmation link is that proof.
        // An administrator's change is trusted, as before.
        $newEmail = isset($userUpdatedData['user_email']) ? wp_unslash($userUpdatedData['user_email']) : '';
        $oldEmail = is_object($userOldData) && isset($userOldData->user_email) ? wp_unslash($userOldData->user_email) : '';
        $addressReason = ($newEmail && isset($userOldData->user_email) && !self::isSameEmail($newEmail, $oldEmail))
            ? self::provenEmailChangeReason($userId, $newEmail)
            : 'unchanged';

        // Match on user_id only, so an account can only rewrite customer rows already linked to it.
        $customers = Customer::where('user_id', $userId)->get();

        if ($addressReason === '') {
            EmailClaimService::markUnverified($userId, $newEmail);
        } elseif ($addressReason === 'verified') {
            // Handled before the name sync below, which may return early. It moves
            // the account's record to the new email itself.
            EmailClaimService::confirmFromHook($userId, $newEmail);
            $customers = Customer::where('user_id', $userId)->get();
        } elseif ($addressReason === 'administrator') {
            EmailClaimService::clearUnverified($userId);
        }

        if (!$customers || count($customers) === 0) {
            return false;
        }

        $keys = ['first_name', 'last_name', 'user_email'];

        if (array_diff_key(array_flip($keys), $userUpdatedData)) {
            return false;
        }

        // profile_update passes wp_insert_user()'s slashed data (O\'Brien).
        $userUpdatedData = wp_unslash($userUpdatedData);

        $email = $userUpdatedData['user_email'];

        // Only check authority when this update actually changed the account email.
        // Otherwise an admin editing a name would carry over an unverified address
        // the account already had. Core slashes the old email, so unslash it too.
        $previousAccountEmail = is_object($userOldData) && isset($userOldData->user_email)
            ? wp_unslash($userOldData->user_email)
            : '';

        // Unknown previous address: run the full check.
        $accountEmailMoved = !$previousAccountEmail
            || !self::isSameEmail($previousAccountEmail, $email);

        // Only a proven change may move the email; names always sync.
        $changeReason = $accountEmailMoved ? self::provenEmailChangeReason($userId, $email) : '';
        $emailIsProven = (bool) $changeReason;

        foreach ($customers as $customer) {
            $data = [
                'first_name' => $userUpdatedData['first_name'],
                'last_name'  => $userUpdatedData['last_name'],
            ];

            $previousEmail = $customer->email;

            // Don't take an address another customer holds. Duplicates make
            // email matching (e.g. mail piping) ambiguous.
            $emailMoved = $emailIsProven
                && !self::isSameEmail($previousEmail, $email)
                && !self::isEmailHeldByAnotherCustomer($email, $customer->id);

            if ($emailMoved) {
                $data['email'] = $email;
            }

            $customer->fill($data);
            $customer->save();

            if ($emailMoved) {
                self::onProvenEmailChange($customer, $previousEmail, $changeReason);
            }
        }

        return true;
    }

    /**
     * How the current email change was authorised: the owner confirmed it through
     * WordPress's link, or someone who can edit the account made it. '' otherwise.
     *
     * @param int $userId
     * @param string $newEmail
     * @return string 'verified', 'administrator', or ''
     */
    public static function provenEmailChangeReason($userId, $newEmail)
    {
        if (self::isWpConfirmedEmailChange($userId, $newEmail)) {
            return 'verified';
        }

        if (self::isAdminAuthorizedEmailChange($userId)) {
            return 'administrator';
        }

        return '';
    }

    /**
     * Whether someone else who can edit this WordPress account, and may see customers'
     * sensitive data in Fluent Support, is changing its email. Editing your own account never counts.
     * edit_user alone is not enough: WooCommerce's shop_manager holds it over customer accounts.
     *
     * @param int $userId
     * @return bool
     */
    public static function isAdminAuthorizedEmailChange($userId)
    {
        $actorId = get_current_user_id();

        if (!$actorId || $actorId === (int) $userId) {
            return false;
        }

        return current_user_can('edit_user', (int) $userId)
            && PermissionManager::currentUserCan('fst_sensitive_data');
    }

    /**
     * Whether this email change came from WordPress's confirmation link.
     *
     * _new_email is still readable while profile_update fires, but the profile form
     * writes it without any click. Only the matching hash in the request proves the
     * link was opened.
     *
     * @param int $userId
     * @param string $newEmail
     * @return bool
     */
    public static function isWpConfirmedEmailChange($userId, $newEmail)
    {
        // Core only applies a confirmed change on the user's own profile page
        // (IS_PROFILE_PAGE). This stops a replayed hash via REST, WP-CLI or another admin.
        if (!defined('IS_PROFILE_PAGE') || !IS_PROFILE_PAGE) {
            return false;
        }

        $pending = get_user_meta($userId, '_new_email', true);

        if (!is_array($pending) || empty($pending['hash']) || empty($pending['newemail'])) {
            return false;
        }

        if (!self::isSameEmail($pending['newemail'], $newEmail)) {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this compares a secret delivered to the user's own inbox; it does not act on request state
        $submitted = isset($_GET['newuseremail'])
            ? sanitize_text_field(wp_unslash($_GET['newuseremail']))
            : '';

        return $submitted && hash_equals($pending['hash'], $submitted);
    }

    /**
     * Side effects of a proven email change. Shared by every path that can move
     * the address, including EmailClaimService.
     *
     * @param \FluentSupport\App\Models\Customer $customer
     * @param string $previousEmail
     * @param string $reason 'verified', 'administrator', 'claimed' or 'agent'
     * @return void
     */
    public static function onProvenEmailChange($customer, $previousEmail, $reason = 'verified')
    {
        // Rotate hashes so signed links sent to the old inbox stop working.
        $tickets = Ticket::where('customer_id', $customer->id)->get();

        foreach ($tickets as $ticket) {
            $ticket->hash = bin2hex(random_bytes(16));
            $ticket->save();
        }

        Activity::create([
            'event_type'  => 'fluent_support/customer_email_changed',
            'person_id'   => $customer->id,
            'person_type' => 'customer',
            'object_id'   => $customer->id,
            'object_type' => 'customer',
            'description' => sprintf(
                self::emailChangeDescription($reason),
                $previousEmail,
                $customer->email
            )
        ]);

        /*
         * Fires after a customer's contact address moves to a newly proven one.
         *
         * @since v2.4.1
         * @param \FluentSupport\App\Models\Customer $customer
         * @param string $previousEmail
         * @param string $reason
         */
        do_action('fluent_support/customer_email_verified_change', $customer, $previousEmail, $reason);
    }

    /**
     * Activity log wording for each way an address can be proven.
     *
     * @param string $reason
     * @return string A sprintf format taking the previous and new addresses
     */
    protected static function emailChangeDescription($reason)
    {
        if ($reason === 'administrator') {
            // translators: 1: previous email address, 2: new email address
            return __('Contact email changed from %1$s to %2$s by an administrator editing the WordPress account.', 'fluent-support');
        }

        if ($reason === 'agent') {
            // translators: 1: previous email address, 2: new email address
            return __('Contact email changed from %1$s to %2$s by a support agent editing the customer.', 'fluent-support');
        }

        if ($reason === 'claimed') {
            // translators: 1: previous email address, 2: new email address
            return __('Contact email changed from %1$s to %2$s, confirmed by the account holder from the support portal.', 'fluent-support');
        }

        // translators: 1: previous email address, 2: new email address
        return __('Contact email changed from %1$s to %2$s, confirmed through WordPress email verification.', 'fluent-support');
    }

    /**
     * @param string $left
     * @param string $right
     * @return bool
     */
    protected static function isSameEmail($left, $right)
    {
        return strtolower(trim((string) $left)) === strtolower(trim((string) $right));
    }

    /**
     * A new account's email is unverified until it proves the inbox, and the
     * customer portal stays closed until then (EmailClaimService).
     *
     * WooCommerce (My Account and checkout), the Store API and many other forms
     * log the registrant in during the same request with no inbox check, so a
     * registration alone proves nothing. A registration that did prove it (our
     * signup code, an administrator, WP-CLI) confirms at once: the flag goes and
     * the account adopts the unlinked customer records on its email.
     *
     * @param int $userId
     * @return void
     */
    public function onWPUserRegister($userId)
    {
        $user = $userId ? get_user_by('ID', $userId) : false;

        if (!$user || !$user->user_email) {
            return;
        }

        EmailClaimService::markUnverified($user->ID, $user->user_email);

        /*
         * Filter whether a newly registered WordPress account may adopt the
         * unlinked customer records on its email at registration. False keeps
         * them unlinked and the email unverified; later inbox proof (the portal
         * link, a password reset) still adopts them. To mark your own
         * registration form as proof of the email, use
         * fluent_support/registration_email_verified instead.
         *
         * @since v2.4.1
         * @param bool $shouldLink
         * @param \WP_User $user
         */
        $mayLink = apply_filters('fluent_support/link_customer_on_user_register', true, $user);

        // With verification turned off (fluent_support/require_email_verification),
        // every registration links at once, as before 2.5.2.
        if (EmailClaimService::isVerificationRequired() && !EmailClaimService::isRegistrationProven($user)) {
            return;
        }

        // A proven registration confirms at once, which clears the mark and adopts
        // the records. If adopting fails, the mark stays and the portal can retry.
        // With linking turned off, the email is still verified; nothing is adopted.
        if ($mayLink) {
            EmailClaimService::confirmFromHook($user->ID, $user->user_email);
        } else {
            EmailClaimService::clearUnverified($user->ID);
        }
    }

    /**
     * @param string $email
     * @param int $customerId
     * @return bool
     */
    protected static function isEmailHeldByAnotherCustomer($email, $customerId)
    {
        if (!$email) {
            return true;
        }

        return (bool) Customer::where('email', $email)
            ->where('id', '!=', $customerId)
            ->first();
    }
}
