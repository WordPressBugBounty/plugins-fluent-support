<?php

namespace FluentSupport\App\Services;

use FluentSupport\App\Models\Activity;
use FluentSupport\App\Models\Attachment;
use FluentSupport\App\Models\Conversation;
use FluentSupport\App\Models\Customer;
use FluentSupport\App\Models\Meta;
use FluentSupport\App\Models\Notification;
use FluentSupport\App\Models\Ticket;
use FluentSupport\App\Modules\Notifications\NotificationService;

/**
 * Moves a customer record onto its WordPress account's new email address once
 * the customer proves they own it.
 *
 * ProfileInfoService won't follow an unverified email change, so the record
 * keeps the old address. The confirmation link goes to the new address and
 * only works for the signed-in account that requested it, so neither the inbox
 * nor the account can move the record alone.
 */
class EmailClaimService
{
    /**
     * How long a claim link stays valid. A fresh one can always be requested
     * from the portal.
     */
    const TTL_SECONDS = DAY_IN_SECONDS;

    /**
     * Mixed into the signature so these tokens can't be replayed against
     * another feature that signs with the same salt.
     */
    const SIGNING_CONTEXT = 'fluent_support_email_claim_v1';

    /**
     * User meta, shared by the Fluent plugins: the account's email is waiting
     * for inbox proof. The value is that address. Set it when an account gets
     * an email nobody checked (most registrations, a self-service email change);
     * delete it on real inbox proof. Fluent Support shows no customer portal
     * while it exists.
     */
    const UNVERIFIED_META_KEY = '_fluent_email_unverified';

    /**
     * The address our own portal signup has just proven with an emailed code,
     * set only while it creates the account.
     *
     * @var string
     */
    public static $provenSignupEmail = '';

    /**
     * @return bool
     */
    public static function isEnabled()
    {
        /*
         * Filter whether customers may move their support address to their
         * WordPress account address from the portal.
         *
         * @since v2.4.1
         * @param bool $enabled
         */
        return (bool) apply_filters('fluent_support/enable_email_claim', true);
    }

    /**
     * What the signed-in account could confirm by email, or null when there is
     * nothing to confirm.
     *
     * Two reasons:
     * - 'unverified': the account's email waits for inbox proof
     *   (UNVERIFIED_META_KEY). The portal shows only the verify screen.
     * - 'diverged': the linked record holds a different address than the account.
     *
     * An address already held by another linked record also returns null. That
     * is a conflict between two accounts and is left for an agent.
     *
     * Pass the customer if you already have it. The portal calls this on every
     * page load.
     *
     * @param \FluentSupport\App\Models\Customer|null $customer
     * @return array|null ['customer' => Customer|null, 'from' => string, 'to' => string, 'reason' => string]
     */
    public static function getDivergence($customer = null)
    {
        $userId = (int) get_current_user_id();

        if (!$userId) {
            return null;
        }

        $user = get_user_by('ID', $userId);

        if (!$user || !$user->user_email) {
            return null;
        }

        $customer = $customer ?: Helper::getCurrentCustomer();

        if ($customer && (int) $customer->user_id !== $userId) {
            return null;
        }

        // Not checked against other accounts' records, so the verify screen looks
        // the same for every account. confirmInboxProof() refuses a conflict.
        if (self::isUnverified($userId)) {
            return [
                'customer' => $customer,
                'from'     => $customer ? $customer->email : $user->user_email,
                'to'       => $user->user_email,
                'reason'   => 'unverified'
            ];
        }

        // The filter turns off moving a support address. Verifying an unverified
        // email above stays on, or the account could never open the portal.
        if (self::isEnabled() && $customer && !self::isSame($customer->email, $user->user_email)
            && !self::heldByLinkedCustomer($user->user_email, $customer->id, $userId)
        ) {
            // Stray records on the new address aren't loaded here. apply() reads
            // them when it acts.
            return [
                'customer' => $customer,
                'from'     => $customer->email,
                'to'       => $user->user_email,
                'reason'   => 'diverged'
            ];
        }

        return null;
    }

    /**
     * Whether the account's email is waiting for inbox proof. The customer
     * portal stays closed until it is proven.
     *
     * @param int $userId
     * @return bool
     */
    public static function isUnverified($userId)
    {
        return $userId && self::isVerificationRequired()
            && (bool) get_user_meta($userId, self::UNVERIFIED_META_KEY, true);
    }

    /**
     * The account holding this email, unless it set the email itself and never
     * proved it. Use it wherever an email decides which account a person is.
     *
     * @param string $email
     * @return \WP_User|false
     */
    public static function ownerOfEmail($email)
    {
        $user = $email ? get_user_by('email', $email) : false;

        return ($user && !self::isUnverified($user->ID)) ? $user : false;
    }

    /**
     * Whether an account must verify its email before it gets the customer portal.
     *
     * @return bool
     */
    public static function isVerificationRequired()
    {
        /*
         * Filter whether accounts must verify their email before the customer
         * portal opens. Return false to go back to the behavior before 2.5.2: no
         * verify screen, and a new account adopts the unlinked customer records
         * on its email at registration.
         *
         * Warning: on a site where any registration logs users in without an
         * email check (WooCommerce account creation, many signup forms), false
         * lets anyone who registers with a customer's email read that customer's
         * tickets.
         *
         * @since v2.5.2
         * @param bool $required
         */
        return (bool) apply_filters('fluent_support/require_email_verification', true);
    }

    /**
     * The account's email is proven; no records are adopted.
     *
     * @param int $userId
     * @return void
     */
    public static function clearUnverified($userId)
    {
        delete_user_meta($userId, self::UNVERIFIED_META_KEY);
    }

    /**
     * Mark the account's email as waiting for inbox proof.
     *
     * @param int $userId
     * @param string $email
     * @return void
     */
    public static function markUnverified($userId, $email)
    {
        update_user_meta($userId, self::UNVERIFIED_META_KEY, self::normalize($email));
    }

    /**
     * Whether the registration that is running proves the new account owns its
     * address. Only then may it adopt the unlinked records on that address
     * straight away.
     *
     * WooCommerce, the Store API checkout and many other registration forms
     * log the registrant in during the same request with no inbox check, so a
     * registration alone proves nothing.
     *
     * @param \WP_User $user
     * @return bool
     */
    public static function isRegistrationProven($user)
    {
        $source = '';

        if (self::$provenSignupEmail && self::isSame(self::$provenSignupEmail, $user->user_email)) {
            // Our portal signup checked a code sent to this address.
            $source = 'portal_signup';
        } elseif (did_action('fluent_auth/before_creating_user') && !has_filter('fluent_auth/verify_signup_email')) {
            // FluentAuth fires this right before it creates a user, after its emailed
            // signup code check. A site that hooks fluent_auth/verify_signup_email
            // may have turned that check off, so its signups stay unverified unless
            // it marks them proven with the filter below.
            $source = 'fluent_auth';
        } elseif (get_current_user_id() && get_current_user_id() !== (int) $user->ID && current_user_can('create_users')) {
            // Somebody who manages users made the account for its owner.
            $source = 'user_manager';
        } elseif (defined('WP_CLI') && WP_CLI) {
            $source = 'cli';
        }

        /*
         * Filter whether the registration that is running proved the new user
         * owns their email address. When true, the account adopts the unlinked
         * customer records on that address at once. When false, the customer
         * portal stays closed until the user verifies the email.
         *
         * Return true only when your registration form checked the inbox, for
         * example with an emailed code or link. A form that logs the user in
         * straight after registration with no such check must return false.
         *
         * @since v2.5.2
         * @param bool     $proven
         * @param \WP_User $user
         * @param string   $source 'portal_signup', 'fluent_auth', 'user_manager', 'cli' or ''.
         */
        return (bool) apply_filters('fluent_support/registration_email_verified', (bool) $source, $user, $source);
    }

    /**
     * The account proved it owns $email: adopt the unlinked records on it and,
     * when the linked record holds an older address, move that record onto it.
     *
     * On the account's own address the oldest record survives, whether it is
     * unlinked or the account's own, so an established record keeps its notes,
     * address and status. Not gated by isEnabled(): that filter turns off the
     * portal's links, not proof that arrives some other way.
     *
     * @param int $userId
     * @param string $email
     * @param \FluentSupport\App\Models\Customer|null $customer The account's record, if already loaded
     * @return string 'confirmed', 'conflict', 'stale' or 'failed'
     */
    public static function confirmInboxProof($userId, $email, $customer = null)
    {
        $user = $userId ? get_user_by('ID', $userId) : false;

        if (!$user || !self::isSame($user->user_email, $email)) {
            return 'stale';
        }

        $email    = $user->user_email;
        $customer = $customer ?: Customer::where('user_id', $user->ID)->orderBy('id', 'ASC')->first();

        if (self::heldByLinkedCustomer($email, $customer ? $customer->id : 0, $user->ID)) {
            return 'conflict';
        }

        if (!$customer || self::isSame($customer->email, $email)) {
            $survivor = Customer::where('email', $email)
                ->where(fn($q) => $q->whereNull('user_id')->orWhere('user_id', 0)->orWhere('user_id', $user->ID))
                ->orderBy('id', 'ASC')
                ->first();

            if ($survivor) {
                if ((int) $survivor->user_id !== (int) $user->ID) {
                    $survivor->user_id = $user->ID;

                    if (!$survivor->save()) {
                        return 'failed';
                    }
                }

                $customer = $survivor;
            }
        }

        if ($customer) {
            try {
                // All of this account's other records fold into it, on any address:
                // the portal only shows one, and the account owns them all.
                $ownOthers = Customer::where('user_id', $user->ID)
                    ->where('id', '!=', $customer->id)
                    ->get();

                foreach ($ownOthers as $own) {
                    self::absorb($own, $customer);
                }

                self::apply($customer, $email);
            } catch (\RuntimeException $e) {
                // absorb() stopped before moving anything; the flag stays for a retry.
                return 'failed';
            }
        }

        delete_user_meta($user->ID, self::UNVERIFIED_META_KEY);

        return 'confirmed';
    }

    /**
     * confirmInboxProof() for hooks that carry the proof inside another
     * request (registration, password reset, sign in). A failure here must not
     * break that request: the account can still confirm from the portal.
     *
     * @param int $userId
     * @param string $email
     * @return void
     */
    public static function confirmFromHook($userId, $email)
    {
        try {
            self::confirmInboxProof($userId, $email);
        } catch (\Throwable $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-only trace of a swallowed failure
                error_log('Fluent Support: email proof for user ' . (int) $userId . ' failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Tell the other Fluent plugins that this account proved its address.
     * Fire it only with real inbox proof.
     *
     * @param int $userId
     * @param string $email
     * @param string $method
     * @return void
     */
    public static function announceEmailVerified($userId, $email, $method)
    {
        /*
         * A Fluent plugin proved that a WordPress user owns their account email.
         * Shared by the Fluent plugins (FluentCRM, FluentCart, Fluent Support).
         *
         * @param array $data {
         *     @type int    $user_id
         *     @type string $email  The proven address.
         *     @type string $source Slug of the plugin that proved it.
         *     @type string $method How it was proven.
         * }
         */
        try {
            do_action('fluent/user_email_verified', [
                'user_id' => (int) $userId,
                'email'   => $email,
                'source'  => 'fluent-support',
                'method'  => $method
            ]);
        } catch (\Throwable $e) {
            // Our proof is recorded. Another plugin's listener must not break this request.
        }
    }

    /**
     * fluent/user_email_verified from another Fluent plugin.
     *
     * @param array $data
     * @return void
     */
    public static function onUserEmailVerified($data)
    {
        if (!is_array($data) || (isset($data['source']) && $data['source'] === 'fluent-support')) {
            return;
        }

        $userId = isset($data['user_id']) ? (int) $data['user_id'] : 0;
        $email = isset($data['email']) && is_string($data['email']) ? $data['email'] : '';

        if ($userId && $email) {
            self::confirmFromHook($userId, $email);
        }
    }

    /**
     * FluentAuth's magic link or email code, or WooCommerce's password reset
     * (it checks the emailed key before it fires its hook).
     *
     * @param \WP_User $user
     * @return void
     */
    public static function onUserInboxProof($user)
    {
        if ($user instanceof \WP_User && $user->user_email) {
            self::confirmFromHook($user->ID, $user->user_email);
        }
    }

    /**
     * password_reset from wp-login.php: check the emailed key while WordPress
     * still accepts it (it is spent once the password is set). Other code may
     * call reset_password() with no key at all, and that proves nothing.
     *
     * @param \WP_User $user
     * @return void
     */
    public static function onPasswordReset($user)
    {
        if (!$user instanceof \WP_User) {
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the emailed reset key is the proof, compared exactly and checked below
        $cookieName = 'wp-resetpass-' . (defined('COOKIEHASH') ? constant('COOKIEHASH') : '');
        $cookie = isset($_COOKIE[$cookieName]) && is_string($_COOKIE[$cookieName]) ? wp_unslash($_COOKIE[$cookieName]) : '';
        $postedKey = isset($_POST['rp_key']) && is_string($_POST['rp_key']) ? wp_unslash($_POST['rp_key']) : '';
        // phpcs:enable

        if (!$cookie || !$postedKey) {
            return;
        }

        $parts = explode(':', $cookie, 2);

        if (count($parts) !== 2 || !hash_equals($parts[1], $postedKey)) {
            return;
        }

        $validated = check_password_reset_key($parts[1], $parts[0]);

        if (is_wp_error($validated) || (int) $validated->ID !== (int) $user->ID) {
            return;
        }

        self::confirmFromHook($user->ID, $validated->user_email);
    }

    /**
     * Mail a confirmation link to the address being claimed.
     *
     * @param array $divergence As returned by getDivergence()
     * @return string '' on success, otherwise an error slug
     */
    public static function issue($divergence)
    {
        $customer = $divergence['customer'];
        $target   = $divergence['to'];
        $userId   = (int) get_current_user_id();

        // Per account, to stop one account mailing many inboxes. Per address,
        // to stop many accounts mailing one inbox.
        $accountKey = 'fs_email_claim_user_' . $userId;
        $targetKey  = 'fs_email_claim_to_' . wp_hash(self::normalize($target));

        if (Helper::hitRateLimit($accountKey, 5, HOUR_IN_SECONDS)
            || Helper::hitRateLimit($targetKey, 5, HOUR_IN_SECONDS)
        ) {
            return 'throttled';
        }

        $link = self::buildConfirmUrl($customer, $target, $userId);

        if (!$link) {
            return 'no_portal';
        }

        $siteName = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);

        $subject = apply_filters(
            'fluent_support/email_claim_mail_subject',
            // translators: %s is the site name
            sprintf(__('[%s] Confirm your support email address', 'fluent-support'), $siteName),
            $customer
        );

        $pStart = '<p style="font-family: Arial, sans-serif; font-size: 16px; font-weight: normal; margin: 0; margin-bottom: 16px;">';

        $body = $pStart . sprintf(
                // translators: %s is the customer's first name
                __('Hello %s,', 'fluent-support'),
                // WordPress doesn't sanitize first_name on save.
                esc_html($customer ? $customer->first_name : wp_get_current_user()->first_name)
            ) . '</p>' .
            $pStart . sprintf(
                // translators: 1: site name, 2: the email address being confirmed
                __('Someone asked to use this address for support messages on %1$s. Confirming will send future support notifications to %2$s and bring any tickets opened from it into your account.', 'fluent-support'),
                $siteName,
                $target
            ) . '</p>' .
            $pStart . '<a style="display: inline-block; background: #2271b1; color: #fff; text-decoration: none; padding: 10px 24px; border-radius: 3px;" href="' . esc_url($link) . '">' .
            esc_html__('Confirm this address', 'fluent-support') . '</a></p>' .
            $pStart . __('You will be asked to sign in first, so this link only works for the account that requested it.', 'fluent-support') . '</p>' .
            $pStart . __('If you did not ask for this, no action is needed and nothing has changed. Your support messages will keep going to the address they go to now.', 'fluent-support') . '</p>';

        /*
         * Filter the body of the support address confirmation email.
         *
         * @since v2.4.1
         * @param string $body
         * @param \FluentSupport\App\Models\Customer|null $customer Null when the account has no record yet
         * @param string $target The address being confirmed
         * @param string $link
         */
        $body = apply_filters('fluent_support/email_claim_mail_body', $body, $customer, $target, $link);

        $message = Helper::loadView('notification', [
            'body'        => $body,
            'pre_header'  => __('Confirm your support email address', 'fluent-support'),
            'show_footer' => false
        ]);

        $sent = wp_mail($target, $subject, $message, ['Content-Type: text/html; charset=UTF-8']);

        if (!$sent) {
            return 'send_failed';
        }

        return '';
    }

    /**
     * Validate a confirmation token against current state.
     *
     * The token binds the record's current address, so applying a claim retires
     * the link. It is not strictly single-use: if the record is moved back to
     * that address before expiry, the link works again.
     *
     * @param string $token
     * @return array ['status' => slug, 'customer' => Customer|null, 'email' => string, 'user_id' => int]. 'customer' is null on 'ok' when the account had no record when the link was sent and still has none.
     */
    public static function resolveClaim($token)
    {
        // Verifying an unverified email works even with address moves turned off.
        if (!self::isEnabled() && !self::isUnverified(get_current_user_id())) {
            return ['status' => 'disabled'];
        }

        $claim = self::parseToken($token);

        if (!$claim) {
            return ['status' => 'invalid'];
        }

        if ($claim['expires'] < time()) {
            return ['status' => 'expired'];
        }

        // Inbox access alone isn't enough. The claiming account must be signed in.
        if ((int) get_current_user_id() !== $claim['user_id']) {
            return ['status' => 'wrong_account'];
        }

        $customer = Customer::where('user_id', $claim['user_id'])->orderBy('id', 'ASC')->first();

        if ($claim['customer_id']) {
            if (!$customer || (int) $customer->id !== $claim['customer_id']) {
                return ['status' => 'invalid'];
            }

            if (!self::isSame($customer->email, $claim['from'])) {
                return ['status' => 'stale'];
            }
        }
        // customer_id 0: the account had no record when the link was sent. A record
        // it gained since is linked to the same account, so it is used.

        $user = get_user_by('ID', $claim['user_id']);

        if (!$user || !self::isSame($user->user_email, $claim['to'])) {
            return ['status' => 'stale'];
        }

        if (self::heldByLinkedCustomer($claim['to'], $customer ? $customer->id : 0, $claim['user_id'])) {
            return ['status' => 'conflict'];
        }

        return [
            'status'   => 'ok',
            'customer' => $customer,
            'email'    => $user->user_email,
            'user_id'  => $claim['user_id']
        ];
    }

    /**
     * Move the record onto the confirmed address and absorb any unlinked record
     * that was already collecting tickets there.
     *
     * @param \FluentSupport\App\Models\Customer $customer
     * @param string $email
     * @return array ['merged' => int, 'tickets' => int]
     * @throws \RuntimeException When a record cannot be saved
     */
    public static function apply($customer, $email)
    {
        $previousEmail = $customer->email;

        $merged = 0;
        $moved  = 0;

        foreach (self::unlinkedRecordsHolding($email, $customer->id) as $duplicate) {
            $moved += self::absorb($duplicate, $customer);
            $merged++;
        }

        if (!self::isSame($previousEmail, $email)) {
            $customer->email = $email;

            // confirmInboxProof() turns this into 'failed' and keeps the flag.
            if (!$customer->save()) {
                throw new \RuntimeException('Could not save customer record #' . (int) $customer->id);
            }

            // Shared with the profile_update path: rotates ticket hashes and logs activity.
            ProfileInfoService::onProvenEmailChange($customer, $previousEmail, 'claimed');
        }

        return ['merged' => $merged, 'tickets' => $moved];
    }

    /**
     * Reparent everything hanging off one customer record onto another, then
     * remove the record it came from.
     *
     * The source is deleted only if a re-read shows it empty. The tables may be
     * MyISAM, so a transaction can't be relied on.
     *
     * @param \FluentSupport\App\Models\Customer $source
     * @param \FluentSupport\App\Models\Customer $target
     * @return int Number of tickets moved
     */
    protected static function absorb($source, $target)
    {
        // The deleted record's details are not lost. They fill the target's empty
        // fields; a value that differs from the target's is kept in the target's
        // note, with the source's own note. A block on the address carries over,
        // so a merge cannot lift it.
        $changed = false;
        $kept = [];

        foreach (['first_name', 'last_name', 'title', 'remote_uid', 'address_line_1', 'address_line_2', 'city', 'state', 'zip', 'country'] as $field) {
            $value = (string) $source->{$field};

            if ($value === '') {
                continue;
            }

            if (empty($target->{$field})) {
                $target->{$field} = $value;
                $changed = true;
            } elseif ((string) $target->{$field} !== $value) {
                $kept[] = $field . ': ' . $value;
            }
        }

        $sourceNote = trim((string) $source->note);

        if ($sourceNote !== '' || $kept) {
            $carried = sprintf(
                // translators: 1: merged customer record id, 2: that record's email address
                __('From customer record #%1$s (%2$s):', 'fluent-support'),
                $source->id,
                $source->email
            ) . "\n" . trim($sourceNote . "\n" . implode("\n", $kept));

            $targetNote = rtrim((string) $target->note);
            $target->note = $targetNote === '' ? $carried : $targetNote . "\n\n" . $carried;
            $changed = true;
        }

        if ($source->isBlocked() && !$target->isBlocked()) {
            $target->status = $source->status;
            $changed = true;
        }

        // Saved before anything moves: if it fails, the source keeps its rows and
        // its details, and nothing is deleted.
        if ($changed && !$target->save()) {
            throw new \RuntimeException('Could not save customer record #' . (int) $target->id);
        }

        $tickets = Ticket::where('customer_id', $source->id)->get();

        foreach ($tickets as $ticket) {
            $ticket->customer_id = $target->id;
            // Saved one by one so Ticket's updating event rotates the hash.
            // A query-builder update would skip it.
            $ticket->save();
        }

        Conversation::where('person_id', $source->id)->update(['person_id' => $target->id]);
        Attachment::where('person_id', $source->id)->update(['person_id' => $target->id]);

        Activity::where('person_type', 'customer')
            ->where('person_id', $source->id)
            ->update(['person_id' => $target->id]);

        Activity::where('object_type', 'customer')
            ->where('object_id', $source->id)
            ->update(['object_id' => $target->id]);

        // Notification tables only exist once internal notifications have been
        // enabled, so check before querying them.
        $hasNotifications = NotificationService::tablesExist();

        if ($hasNotifications) {
            Notification::where('actor_id', $source->id)
                ->update(['actor_id' => $target->id]);
        }

        self::mergeMeta($source, $target);


        /*
         * Fires while one customer record is merged into another, after core
         * rows have moved and before the source record is removed. Move any
         * rows keyed by person id here. Pro moves time tracking on this hook.
         *
         * @since v2.4.1
         * @param \FluentSupport\App\Models\Customer $source Record being absorbed
         * @param \FluentSupport\App\Models\Customer $target Record it is folded into
         */
        do_action('fluent_support/merging_customer_records', $source, $target);

        $sourceId      = $source->id;
        $sourceEmail   = $source->email;
        $ticketsMoved  = count($tickets);

        $remaining = Ticket::where('customer_id', $sourceId)->count()
            + Conversation::where('person_id', $sourceId)->count()
            + Attachment::where('person_id', $sourceId)->count();

        if ($hasNotifications) {
            $remaining += Notification::where('actor_id', $sourceId)->count();
        }

        if ($remaining === 0) {
            $source->deleteAllMeta();
            $source->delete();
        }

        Activity::create([
            'event_type'  => 'fluent_support/customer_records_merged',
            'person_id'   => $target->id,
            'person_type' => 'customer',
            'object_id'   => $target->id,
            'object_type' => 'customer',
            'description' => $remaining === 0
                ? sprintf(
                    // translators: 1: merged customer record id, 2: that record's email address, 3: number of tickets moved
                    _n(
                        'Merged customer record #%1$s (%2$s) into this one after the address was confirmed. %3$s ticket moved and its shared link was reissued.',
                        'Merged customer record #%1$s (%2$s) into this one after the address was confirmed. %3$s tickets moved and their shared links were reissued.',
                        $ticketsMoved,
                        'fluent-support'
                    ),
                    $sourceId,
                    $sourceEmail,
                    $ticketsMoved
                )
                : sprintf(
                    // translators: 1: customer record id, 2: that record's email address, 3: number of tickets moved
                    _n(
                        'Moved %3$s ticket from customer record #%1$s (%2$s) into this one after the address was confirmed. That record still holds other data and was kept.',
                        'Moved %3$s tickets from customer record #%1$s (%2$s) into this one after the address was confirmed. That record still holds other data and was kept.',
                        $ticketsMoved,
                        'fluent-support'
                    ),
                    $sourceId,
                    $sourceEmail,
                    $ticketsMoved
                )
        ]);

        return $ticketsMoved;
    }

    /**
     * Move person meta the target doesn't already have. The target's own keys win.
     *
     * @param \FluentSupport\App\Models\Customer $source
     * @param \FluentSupport\App\Models\Customer $target
     * @return void
     */
    protected static function mergeMeta($source, $target)
    {
        $sourceMeta = Meta::where('object_type', 'person_meta')
            ->where('object_id', $source->id)
            ->get();

        if (!$sourceMeta || count($sourceMeta) === 0) {
            return;
        }

        $existing = Meta::where('object_type', 'person_meta')
            ->where('object_id', $target->id)
            ->get()
            ->pluck('key')
            ->toArray();

        foreach ($sourceMeta as $meta) {
            if (in_array($meta->key, $existing, true)) {
                continue;
            }

            $meta->object_id = $target->id;
            $meta->save();
        }
    }

    /**
     * @param \FluentSupport\App\Models\Customer|null $customer The account's record; null when it has none yet
     * @param string $target
     * @param int $userId
     * @return string
     */
    public static function buildConfirmUrl($customer, $target, $userId = 0)
    {
        $baseUrl = Helper::getPortalBaseUrl();

        if (!$baseUrl) {
            return '';
        }

        $token = self::buildToken(
            $customer ? $customer->id : 0,
            $customer ? $customer->user_id : $userId,
            $customer ? $customer->email : $target,
            $target,
            time() + self::TTL_SECONDS
        );

        return add_query_arg([
            'fs_view'  => 'email_claim',
            'fs_claim' => $token
        ], $baseUrl);
    }

    /**
     * URL the portal notice points at to request a confirmation email.
     *
     * Nonced because following it sends mail.
     *
     * @return string
     */
    public static function buildRequestUrl()
    {
        $baseUrl = Helper::getPortalBaseUrl();

        if (!$baseUrl) {
            return '';
        }

        return add_query_arg([
            'fs_view'         => 'email_claim',
            'fs_claim_action' => 'send',
            '_wpnonce'        => wp_create_nonce('fs_email_claim_send')
        ], $baseUrl);
    }

    /**
     * @param int $customerId
     * @param int $userId
     * @param string $from Address the record holds now
     * @param string $to Address being claimed
     * @param int $expires
     * @return string
     */
    public static function buildToken($customerId, $userId, $from, $to, $expires)
    {
        // Encoded because is_email() accepts '|' in the local part.
        $payload = implode('|', [
            (int) $customerId,
            (int) $userId,
            rawurlencode(self::normalize($from)),
            rawurlencode(self::normalize($to)),
            (int) $expires
        ]);

        $raw = $payload . '|' . self::sign($payload);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * @param string $token
     * @return array|null
     */
    protected static function parseToken($token)
    {
        $token = (string) $token;

        if (!$token || !preg_match('/^[A-Za-z0-9_-]+$/', $token)) {
            return null;
        }

        $raw = base64_decode(strtr($token, '-_', '+/'), true);

        if (!$raw) {
            return null;
        }

        $parts = explode('|', $raw);

        if (count($parts) !== 6) {
            return null;
        }

        list($customerId, $userId, $from, $to, $expires, $signature) = $parts;

        $payload = implode('|', [$customerId, $userId, $from, $to, $expires]);

        if (!hash_equals(self::sign($payload), $signature)) {
            return null;
        }

        // Decode only after verifying the signature over the encoded string.
        return [
            'customer_id' => (int) $customerId,
            'user_id'     => (int) $userId,
            'from'        => rawurldecode($from),
            'to'          => rawurldecode($to),
            'expires'     => (int) $expires
        ];
    }

    /**
     * @param string $payload
     * @return string
     */
    protected static function sign($payload)
    {
        return hash_hmac('sha256', self::SIGNING_CONTEXT . '|' . $payload, wp_salt('auth'));
    }

    /**
     * Records on this address with no WordPress account. Only these may be
     * absorbed by a claim.
     *
     * @param string $email
     * @param int $excludeId
     * @return \FluentSupport\Framework\Support\Collection
     */
    protected static function unlinkedRecordsHolding($email, $excludeId)
    {
        return Customer::where('email', $email)
            ->where('id', '!=', $excludeId)
            ->unclaimed()
            ->orderBy('id', 'ASC')
            ->get();
    }

    /**
     * Whether another account's customer record already holds this address.
     *
     * @param string $email
     * @param int $excludeId
     * @param int $userId Records linked to this account are its own, not another's
     * @return bool
     */
    protected static function heldByLinkedCustomer($email, $excludeId, $userId = 0)
    {
        if (!$email) {
            return true;
        }

        $query = Customer::where('email', $email)
            ->where('id', '!=', $excludeId)
            ->claimed();

        if ($userId) {
            $query->where('user_id', '!=', $userId);
        }

        return (bool) $query->first();
    }

    /**
     * @param string $email
     * @return string
     */
    protected static function normalize($email)
    {
        return strtolower(trim((string) $email));
    }

    /**
     * @param string $left
     * @param string $right
     * @return bool
     */
    protected static function isSame($left, $right)
    {
        return self::normalize($left) === self::normalize($right);
    }
}
