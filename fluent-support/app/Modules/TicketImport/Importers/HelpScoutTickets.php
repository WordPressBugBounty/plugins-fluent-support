<?php
namespace FluentSupport\App\Modules\TicketImport\Importers;

use FluentSupport\App\Exceptions\ApiException;
use FluentSupport\App\Models\Meta;
use FluentSupport\App\Services\Helper;
use FluentSupport\App\Services\Includes\FileSystem;

class HelpScoutTickets extends BaseImporter
{
    protected $handler = 'helpscout';
    public $accessToken;
    public $mailbox_id;
    private $apiUrl = 'https://api.helpscout.net/v2/';
    protected $limit = 25;
    private $totalPage;
    private $currentPage;
    private $totalTickets;
    private $originId;
    private $retryAfter = 0;
    // Help Scout's own page size (it does not take a size parameter). 25 until a list answer says otherwise.
    private $sourcePageSize = 25;
    private $alreadyImported = 0;

    public function stats()
    {
        $metadata = Meta::where('object_type', '_fs_helpscout_migration_info')->first();
        $previouslyImported = Helper::safeUnserialize($metadata->value ?? []);
        if (isset($metadata->key)) {
            $previouslyImported['mailbox_id'] = $metadata->key;
        }

        return [
            'name'          => esc_html('Help Scout'),
            'handler'       => $this->handler,
            'type'          => 'sass',
            'last_migrated' => get_option('_fs_migrate_helpscout'),
            'previously_imported' => $previouslyImported,
        ];
    }

    public function doMigration($page, $handler)
    {
        $this->handler = $handler;

        $this->currentPage = (int) $page;

        $tickets = $this->getTickets($page);
        $results = $this->migrateTickets($tickets);

        // Rate limited part way: what was fetched is saved, and the same page runs
        // again after the wait (its imported tickets are skipped without an API call).
        $rateLimited = $this->retryAfter > 0;

        $hasMore = $rateLimited || $this->currentPage < $this->totalPage;
        $completedNow = count($results['inserts']) + $this->alreadyImported;
        $completedTickets = $completedNow + (($this->currentPage - 1) * $this->sourcePageSize);
        $remainingTickets = max(0, $this->totalTickets - $completedTickets);
        $completed = $this->totalTickets > 0 ? min(100, intval(($completedTickets / $this->totalTickets) * 100)) : 0;

        $response = [
            'handler'       => $this->handler,
            'insert_ids'    => $results['inserts'],
            'skips'         => count($results['skips']) + $this->alreadyImported,
            'has_more'      => $hasMore,
            'completed'     => $completed,
            'imported_page' => $page,
            'total_pages'   => $this->totalPage,
            'next_page'     => $rateLimited ? (int) $page : $page + 1,
            'total_tickets' => $this->totalTickets,
            'remaining'     => $remainingTickets,
        ];

        if ($rateLimited) {
            // The browser (or WP-CLI) waits this long, then asks for next_page again.
            // Never wait here: a web request would hit the host's time limit.
            $response['rate_limited'] = true;
            $response['retry_after'] = $this->retryAfter;
        }

        if ($hasMore) {
            $previousValue = Meta::where('object_type', '_fs_helpscout_migration_info')->first();
            if ($previousValue) {
                Meta::where('object_type', '_fs_helpscout_migration_info')->update([
                    'key' => $this->mailbox_id,
                    'value' => maybe_serialize($response)
                ]);
            } else {
                Meta::insert([
                    'object_type' => '_fs_helpscout_migration_info',
                    'key'         => $this->mailbox_id,
                    'value'       => maybe_serialize($response)
                ]);
            }
            return $response;
        }

        Meta::where('object_type', '_fs_helpscout_migration_info')->delete();
        $response['message'] = __('All tickets have been imported successfully', 'fluent-support');
        update_option('_fs_migrate_helpscout', current_time('mysql'), 'no');
        return $response;
    }

    // This method will get all tickets from Help Scout
    private function getTickets($page)
    {
        $response = $this->request('conversations?mailbox=' . $this->mailbox_id . '&page=' . $page . '&status=all');
        if ($response === null) {
            return [];
        }

        $tickets = self::conversationsOnPage($response, $page);

        $this->totalPage = (int) $response['page']['totalPages'];
        $this->currentPage = (int) $page;
        $this->totalTickets = (int) $response['page']['totalElements'];
        if (!empty($response['page']['size'])) {
            $this->sourcePageSize = (int) $response['page']['size'];
        }

        $formattedTickets = [];
        foreach ($tickets as $ticket) {
            // A page re-run after a rate limit: do not fetch what is already here.
            if ($this->isMigrated(intval($ticket['id']))) {
                $this->alreadyImported++;
                continue;
            }

            $ticketData = $this->bindOrginalTicketAndReplies($ticket['id']);
            if ($ticketData === null) {
                break; // Rate limited: import what we have, the rest comes on the re-run.
            }
            if ($ticketData) {
                $formattedTickets[] = $ticketData;
            }
        }

        return $formattedTickets;
    }

    /**
     * The conversations on one list page, or an error when the answer cannot be
     * trusted. A broken answer must never pass as an empty last page: that would
     * report the import finished and clear its resume point.
     *
     * Only a page past totalPages may be empty (the mailbox has fewer pages now).
     *
     * @param array $response The decoded list answer.
     * @param int   $page     The page we asked for.
     * @return array Conversations, each with a numeric id.
     * @throws ApiException
     */
    public static function conversationsOnPage($response, $page)
    {
        $paging = $response['page'] ?? null;
        $valid = is_array($paging);
        foreach (['totalPages', 'totalElements', 'number'] as $key) {
            $valid = $valid && isset($paging[$key]) && is_numeric($paging[$key]);
        }

        $conversations = $response['_embedded']['conversations'] ?? null;

        if ($valid && (int) $page <= (int) $paging['totalPages']) {
            $valid = (int) $paging['number'] === (int) $page && is_array($conversations) && $conversations;
            foreach ((array) $conversations as $conversation) {
                $valid = $valid && isset($conversation['id']) && is_numeric($conversation['id']);
            }
        }

        if (!$valid) {
            throw ApiException::invalid(esc_html__('Help Scout sent a conversation list that could not be read. Try the import again.', 'fluent-support'));
        }

        return is_array($conversations) ? $conversations : [];
    }

    /**
     * GET a Help Scout API path and decode the JSON body.
     *
     * A 429 (rate limit), 502 or 503 does not wait here: it records how long Help
     * Scout asks us to wait in $retryAfter and returns null. doMigration() then
     * hands that wait to the browser or WP-CLI. Any other non-200 answer stops
     * the import with its status.
     *
     * @param string $path Path under the v2 API, with its query string.
     * @return array|null Null when rate limited.
     * @throws ApiException
     */
    private function request($path)
    {
        $request = wp_safe_remote_get($this->apiUrl . $path, [
            'headers'     => [
                'Authorization' => 'Bearer ' . $this->accessToken
            ],
            'timeout'     => 60,
            'redirection' => 0
        ]);

        if (is_wp_error($request)) {
            /* translators: %s: error message */
            throw ApiException::invalid(esc_html(sprintf(__('Help Scout could not be reached: %s', 'fluent-support'), $request->get_error_message())));
        }

        $code = (int) wp_remote_retrieve_response_code($request);

        if (in_array($code, [429, 502, 503], true)) {
            $this->retryAfter = self::retryAfterSeconds(
                wp_remote_retrieve_header($request, 'x-ratelimit-retry-after'),
                wp_remote_retrieve_header($request, 'retry-after')
            );
            return null;
        }

        if ($code === 401) {
            throw ApiException::invalid(esc_html__('Help Scout did not accept the access token. Connect Help Scout again.', 'fluent-support'));
        }

        if ($code !== 200) {
            /* translators: %d: HTTP status code */
            throw ApiException::invalid(esc_html(sprintf(__('Help Scout answered with HTTP %d.', 'fluent-support'), $code)));
        }

        $response = json_decode(wp_remote_retrieve_body($request), true);

        if (!is_array($response)) {
            throw ApiException::invalid(esc_html__('Help Scout sent an answer that is not valid JSON. Try the import again.', 'fluent-support'));
        }

        return $response;
    }

    /**
     * How long Help Scout asks us to wait, in seconds, in full: the caller waits,
     * not this request, so there is no time limit to cap it for.
     *
     * @param string|array $rateLimitHeader X-RateLimit-Retry-After (seconds).
     * @param string|array $retryAfterHeader Retry-After (seconds or an HTTP date).
     * @return int At least 1; 10 when neither header says.
     */
    public static function retryAfterSeconds($rateLimitHeader, $retryAfterHeader)
    {
        foreach ([$rateLimitHeader, $retryAfterHeader] as $value) {
            $value = trim((string) (is_array($value) ? reset($value) : $value));
            if ($value === '') {
                continue;
            }
            if (ctype_digit($value)) {
                return max(1, (int) $value);
            }
            $at = strtotime($value);
            if ($at) {
                return max(1, $at - time());
            }
        }

        return 10;
    }

    /**
     * Where a Help Scout thread goes in Fluent Support, or null to leave it out.
     *
     * Only the thread types a customer saw become responses (an allow list):
     * customer, reply, message, chat and beaconchat. A lineitem is an activity
     * line. Every other type stays agent-only as a note: note is a private note,
     * phone is an agent's call log, forwardparent / forwardchild are forwards to
     * someone else, and a type Help Scout adds later stays private until mapped.
     * Threads that are not published (draft, underReview, hidden) are left out.
     *
     * @param array $thread A thread from the Help Scout API.
     * @return string|null 'response', 'note', 'internal_info' or null.
     */
    public static function threadConversationType($thread)
    {
        $state = $thread['state'] ?? 'published';
        if ($state !== 'published') {
            return null;
        }

        $type = $thread['type'] ?? '';

        if ($type === 'lineitem') {
            return 'internal_info';
        }

        if (in_array($type, ['customer', 'reply', 'message', 'chat', 'beaconchat'], true)) {
            return 'response';
        }

        return 'note';
    }

    /**
     * One Help Scout conversation as ticket data for migrateTicket().
     *
     * @param int $ticketId
     * @return array|null Empty when the conversation has no threads, null when rate limited.
     */
    private function bindOrginalTicketAndReplies($ticketId)
    {
        $response = $this->request('conversations/' . $ticketId . '?embed=threads');
        if ($response === null) {
            return null;
        }

        $formattedReplies = [];
        $ticketData = [];
        $customerData = $response['primaryCustomer'] ?? [];

        // Help Scout lists threads newest first; work oldest first.
        $threads = array_reverse($response['_embedded']['threads'] ?? []);

        // The ticket body is the oldest thread the customer saw. An older note,
        // draft or activity line must never become the body: the portal shows it.
        $opening = null;
        foreach ($threads as $index => $thread) {
            if (self::threadConversationType($thread) === 'response') {
                $opening = $thread;
                unset($threads[$index]);
                break;
            }
        }

        if ($opening || $threads) {
            $customer = $this->getPerson($this->formatPersonData($customerData), 'customer');
            if (!$customer) {
                return [];
            }
            $this->originId = intval($response['id']);

            if (isset($opening['body'])) {
                $content = wp_kses_post(Helper::decodeNonMarkupEntities($opening['body']));
            } else {
                // No thread the customer saw. Help Scout's preview may be a note's text, so use the subject.
                $content = '<p>' . esc_html($response['subject'] ?? '') . '</p>';
            }

            $waitingTime = $response['customerWaitingSince']['time'] ?? $response['createdAt'] ?? null;
            $waitingSince = $waitingTime ? $this->siteTime($waitingTime) : null;
            $createdAt = $response['createdAt'] ?? null;

            $ticketData = [
                'origin_id'              => $this->originId,
                'source'                 => 'helpscout',
                'title'                  => isset($response['subject']) ? $response['subject'] : mb_substr(wp_strip_all_tags($content), 0, 150),
                'content'                => $content,
                'customer'               => $customer,
                'created_at'             => $createdAt ? $this->siteTime($createdAt) : null,
                'updated_at'             => $createdAt ? $this->siteTime($createdAt) : null,
                'waiting_since'          => $waitingSince,
                'last_customer_response' => NULL,
                'last_agent_response'    => NULL,
            ];

            $status = $response['status'] ?? '';
            if (($response['threads'] ?? 0) == 0 && $status == 'active') {
                $ticketData['status'] = 'closed';
            } elseif ($status == 'closed') {
                $ticketData['status'] = 'closed';
            } else {
                $ticketData['status'] = 'active';
            }

            if (!empty($opening['_embedded']['attachments'])) {
                $ticketData['attachments'] = $this->download($opening['_embedded']['attachments']);
            }

            foreach ($threads as $reply) {
                $conversationType = self::threadConversationType($reply);
                if (!$conversationType) {
                    continue;
                }

                $repliedBy = $this->formatPersonData($reply['createdBy'] ?? []);
                if (empty($repliedBy['email'])) {
                    continue; // No author to put on it.
                }

                $isLineItem = $conversationType === 'internal_info';
                $isCustomer = strtolower((string) $customer->email) === strtolower($repliedBy['email']);
                $replyCreatedAt = $reply['createdAt'] ?? null;

                $formattedReplies[] = [
                    'content'           => wp_kses_post(Helper::decodeNonMarkupEntities($isLineItem ? ($reply['action']['text'] ?? '') : ($reply['body'] ?? ''))),
                    'conversation_type' => $conversationType,
                    'created_at'        => $replyCreatedAt ? $this->siteTime($replyCreatedAt) : null,
                    'updated_at'        => $replyCreatedAt ? $this->siteTime($replyCreatedAt) : null,
                    'is_customer_reply' => $conversationType === 'response' && $isCustomer,
                    'user'              => $repliedBy,
                    'attachments'       => $this->download($reply['_embedded']['attachments'] ?? []),
                ];
            }
            $ticketData['replies'] = $formattedReplies;
        }

        return $ticketData;
    }


    private function formatPersonData($personData)
    {
        return [
            'first_name' => $personData['first'] ?? '',
            'last_name'  => $personData['last'] ?? '',
            'email'      => isset($personData['email']) ? $personData['email'] : null,
        ];
    }

    // This method will download attachments from Help Scout
    // It will create a new folder for each ticket and store attachments in it with their original name
    // Example folder name: helpscout-ticket-{helpscout_ticket_id}
    private function download($attachments)
    {
        $formattedAttachments = [];

        if (empty($attachments) || !is_array($attachments) || count($attachments) < 1) {
            return $formattedAttachments;
        }

        foreach ($attachments as $attachment){
            $remoteUrl = $attachment['_links']['web']['href'] ?? '';
            if (!$remoteUrl) {
                continue;
            }
            $fileName = basename($remoteUrl);
            [$baseDir, $baseUrl, $storedName] = self::attachmentTarget('helpscout-ticket-' . (int) $this->originId, $attachment['id'] ?? $remoteUrl, $fileName);

            $filePath = self::downloadFile($remoteUrl, $baseDir, $storedName);

            if (is_wp_error($filePath) || !$filePath) {
                continue;
            }

            $fileInfo = wp_check_filetype($filePath, FileSystem::ticketMimeTypes());
            $fileUrl = $baseUrl . basename($filePath);

            $formattedAttachments[] = [
                'full_url'  => $fileUrl,
                'title'     => $fileName,
                'file_path' => $filePath,
                'driver'    => 'local',
                'status'    => 'active',
                'file_type' => (!empty($fileInfo['type'])) ? $fileInfo['type'] : ''
            ];
        }
        return $formattedAttachments;
    }

    public function setAccessToken($accessToken)
    {
        $this->accessToken = $accessToken;
    }

    public function setMailboxId($mailbox_id)
    {
        $this->mailbox_id = $mailbox_id;
    }

    public function deleteTickets($page)
    {
        return;
    }
}
