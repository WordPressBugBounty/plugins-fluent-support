<?php

namespace FluentSupport\App\Services\Tickets\Importer;

use FluentSupport\App\Models\Agent;
use FluentSupport\App\Models\Attachment;
use FluentSupport\App\Models\Customer;
use FluentSupport\App\Models\Person;
use FluentSupport\App\Models\Ticket;
use FluentSupport\App\Services\Helper;
use FluentSupport\Framework\Support\Arr;

abstract class BaseImporter
{
    protected $db;
    protected $handler = '';
    protected $mailbox;
    protected $limit = 20;
    protected $ticketUpdatedSince;

    public function __construct()
    {
        $this->db = Helper::FluentSupport('db');
        $this->mailbox = Helper::getDefaultMailBox();
        $this->limit = apply_filters('fluent_support/ticket_import_chunk_limit', 20);
        $this->ticketUpdatedSince = apply_filters('fluent_support/fs_tickets_updated_since', '2010-01-19T02:00:00Z');
    }
    /**
     * Ticket stats from the source helpdesk.
     *
     * @return array
     */
    abstract public function stats();

    /**
     * @param int $page
     * @param string $handler
     * @return array
     */
    abstract public function doMigration($page, $handler);

    /**
     * Delete the source helpdesk's tickets after a successful migration.
     *
     * @param int $page
     * @return array
     */
    abstract public function deleteTickets($page);

    /**
     * @param array $tickets
     * @return array
     */
    public function migrateTickets($tickets)
    {
        $insertIds = [];
        $skips = [];
        foreach ($tickets as $ticket) {
            $createdTicket = $this->migrateTicket($ticket);
            if ($createdTicket) {
                $insertIds[] = $createdTicket->id;
            } else {
                $skips[] = $ticket;
            }
        }

        return [
            'inserts' => $insertIds,
            'skips'   => $skips
        ];
    }

    /**
     * @param array $ticketData
     * @return \FluentSupport\App\Models\Ticket|false
     */
    public function migrateTicket($ticketData)
    {
        if ($this->isMigrated($ticketData['origin_id'])) {
            return false;
        }

        $fillables = (new Ticket())->getFillable();
        $fillables[] = 'created_at';
        $fillables[] = 'updated_at';

        $data = array_filter(Arr::only($ticketData, $fillables));

        if (!isset($data['content'])) {
            $data['content'] = '';
        }

        $data['customer_id'] = $ticketData['customer']['id'];

        if (!empty($ticketData['agent'])) {
            $data['agent_id'] = $ticketData['agent']['id'];
        }

        if (empty($ticketData['mailbox_id']) && $this->mailbox) {
            $data['mailbox_id'] = $this->mailbox->id;
        }

        $data = $this->addMetaData($data);

        $createdTicketId = $this->db->table('fs_tickets')
            ->insertGetId($data);

        if (!$createdTicketId) {
            return false;
        }

        $createdTicket = Ticket::find($createdTicketId);


        if (!empty($ticketData['attachments'])) {
            foreach ($ticketData['attachments'] as $attachmentData) {
                $attachmentData['person_id'] = $createdTicket->customer_id;
                $attachmentData['ticket_id'] = $createdTicket->id;
                Attachment::create($attachmentData);
            }
        }

        if (!$createdTicket) {
            return false;
        }

        Helper::updateTicketMeta($createdTicket->id, '_' . $this->handler . '_origin_id', $ticketData['origin_id']);

        if (empty($ticketData['replies'])) {
            return $createdTicket;
        }

        // Worked out from the replies alone. Some sources pre-fill the final
        // times, and replaying against those would stop waiting_since moving.
        $lastAgentResponseTime = null;
        $lastCustomerResponseTime = null;
        $waitingSince = $createdTicket->waiting_since;
        $responseCount = 0;
        $firstResponseTimestamp = false;

        $defualtAgentId = false;

        foreach ($ticketData['replies'] as $reply) {

            $replyData = Arr::only($reply, [
                'content',
                'conversation_type',
                'created_at',
                'updated_at'
            ]);

            if (!isset($replyData['content']) || empty($replyData['content'])) {
                continue;
            }

            $replyData['ticket_id'] = $createdTicket->id;
            $replyData['source'] = $this->handler;
            $replyData['content_hash'] = md5($replyData['content']);

            $person = ($reply['is_customer_reply']) ? $this->getPerson($reply['user']) : $this->getPerson($reply['user'], 'agent');

            if (!$person) {
                continue;
            }

            $replyData['person_id'] = intval($person->id);

            if ($replyData['conversation_type'] == 'response') {
                $responseCount++;
            }

            // Same bookkeeping as ResponseService: waiting_since starts when the
            // other side replied last and this reply changes whose turn it is.
            $replyCreatedAt = (string) ($replyData['created_at'] ?? '');

            if (!$replyCreatedAt) {
                // No time to place it by.
            } else if ($reply['is_customer_reply']) {
                if ($lastAgentResponseTime && strtotime($lastAgentResponseTime) > strtotime((string) $lastCustomerResponseTime)) {
                    $waitingSince = $replyCreatedAt;
                }
                if (strtotime((string) $lastCustomerResponseTime) < strtotime($replyCreatedAt)) {
                    $lastCustomerResponseTime = $replyCreatedAt;
                }
            } else if ($replyData['conversation_type'] == 'response') {
                if (!$firstResponseTimestamp) {
                    $firstResponseTimestamp = $replyCreatedAt;
                }

                if (strtotime((string) $lastAgentResponseTime) < strtotime($replyCreatedAt)) {
                    $lastAgentResponseTime = $replyCreatedAt;
                    $waitingSince = $replyCreatedAt;
                }

                $defualtAgentId  = $person->id;
            }

            $conversionId = $this->db->table('fs_conversations')
                ->insertGetId($replyData);

            if (!empty($reply['attachments'])) {
                foreach ($reply['attachments'] as $attachmentData) {
                    $attachmentData['ticket_id'] = $createdTicket->id;
                    $attachmentData['person_id'] = $person->id;
                    $attachmentData['conversation_id'] = $conversionId;
                    Attachment::create($attachmentData);
                }
            }
        }

        $ticketUpdateData = array_filter([
            'last_agent_response'    => $lastAgentResponseTime ?: $createdTicket->last_agent_response,
            'last_customer_response' => $lastCustomerResponseTime ?: $createdTicket->last_customer_response,
            'waiting_since'          => $waitingSince,
            'response_count'         => $responseCount
        ]);

        $createdAt = (string) $createdTicket->created_at;

        if(!$createdTicket->agent_id && $defualtAgentId) {
            $ticketUpdateData['agent_id'] = $defualtAgentId;
        }

        if ($firstResponseTimestamp && $createdAt) {
            $ticketUpdateData['first_response_time'] = strtotime($firstResponseTimestamp) - strtotime($createdAt);
        }

        if ($createdTicket->status == 'closed' && !empty($createdTicket->resolved_at) && $createdAt) {
            $ticketUpdateData['total_close_time'] = strtotime((string) $createdTicket->resolved_at) - strtotime($createdAt);
        }

        if ($ticketUpdateData) {
            $createdTicket->fill($ticketUpdateData);
            $createdTicket->save();
        }

        return $createdTicket;
    }

    /**
     * Find or create the customer/agent for an imported ticket or reply.
     *
     * @param array $personData
     * @param string $type 'customer' or 'agent'
     * @return object|false $person
     */
    protected function getPerson($personData, $type = 'customer')
    {

        static $cachedPerson = [];

        $personData = (array) $personData;

        if (!empty($personData['user_id'])) {
            if (isset($cachedPerson[$personData['user_id'] . '_' . $type])) {
                return $cachedPerson[$personData['user_id'] . '_' . $type];
            }
        }

        if ($type == 'customer') {
            if (!empty($personData['user_id']) || !empty($personData['email'])) {
                $person = Customer::maybeCreateCustomer($personData);
                if ($person) {
                    $cachedPerson[$person->user_id . '_' . $type] = $person;
                }
                return $person;
            }
            return false;
        }

        if (!empty($personData['user_id'])) {
            $person = Person::where('user_id', $personData['user_id'])
                ->where('person_type', $type)
                ->first();
            if ($person) {
                $cachedPerson[$person->user_id . '_' . $type] = $person;

                return $person;
            }
        }

        if (!empty($personData['email'])) {
            $person = Person::where('email', $personData['email'])
                ->where('person_type', $type)
                ->first();
            if ($person) {
                $cachedPerson[$person->user_id . '_' . $type] = $person;
                return $person;
            }
        }

        $user = false;

        if (!empty($personData['user_id'])) {
            $user = get_user_by('ID', $personData['user_id']);
        } else if (!empty($personData['email'])) {
            $user = get_user_by('email', $personData['email']);
        }

        if (!$user && 'agent' == $type) {
            $person = Agent::updateOrCreate(
                [
                    'email' => Arr::get($personData, 'email'),
                ],
                [
                    'first_name' => $personData['first_name'] ?? '',
                    'last_name'  => $personData['last_name'] ?? '',
                    'email'      => $personData['email'] ?? '',
                    'type'       => $type
                ]
            );

            return $person;
        }


        if ($user){
            $personData['user_id'] = $user->ID;
            $personData['first_name'] = $user->first_name;
            $personData['last_name'] = $user->last_name;
            $personData['last_name'] = $user->last_name;
            $personData['email'] = $user->user_email;

            if (empty($personData['full_name'])) {
                $personData['full_name'] = $user->display_name;
            }

        }

        if (empty($personData['first_name']) && $personData['last_name'] && !empty($personData['name'])) {
            $fullNameArray = explode(' ', $personData['name']);
            $personData['first_name'] = array_shift($fullNameArray);
            if ($fullNameArray) {
                $personData['last_name'] = implode(' ', $fullNameArray);
            }
            unset($personData['name']);
        }


        $personData['person_type'] = $type;

        $person = Person::create($personData);
        $cachedPerson[$person->user_id . '_' . $type] = $person;
        return $person;
    }

    protected function fallbackAgentId()
    {
        $agent = Person::where('person_type', 'agent')
            ->oldest('id')
            ->select(['id'])
            ->first();

        return (int)$agent->id;
    }

    protected function isMigrated($originId)
    {
        $exist = $this->db->table('fs_meta')
            ->where('object_type', 'ticket_meta')
            ->where('key', '_' . $this->handler . '_origin_id')
            ->where('value', $originId)
            ->first();

        return !!$exist;
    }

    protected function addMetaData($ticketData)
    {
        if (empty($ticketData['slug'])) {
            $ticketData['slug'] = Ticket::slugify($ticketData['title']);
        }

        // Same 128-bit bearer hash as Ticket::creating(); insertGetId() skips that hook.
        $ticketData['hash'] = bin2hex(random_bytes(16));

        $ticketData['content_hash'] = md5($ticketData['content']);

        if (empty($ticketData['created_at'])) {
            $ticketData['created_at'] = current_time('mysql');
        }
        if (empty($ticketData['updated_at'])) {
            $ticketData['updated_at'] = current_time('mysql');
        }

        // The ticket itself is the customer's first message: the import's
        // times, not the moment of importing, which made every imported ticket
        // look freshly answered by the customer.
        if (empty($ticketData['last_customer_response'])) {
            $ticketData['last_customer_response'] = $ticketData['created_at'];
        }

        if (empty($ticketData['waiting_since'])) {
            $ticketData['waiting_since'] = $ticketData['created_at'];
        }

        return $ticketData;
    }


    public function resolvePerson($personUserId)
    {
        $person = get_user_by('ID', $personUserId);

        if (!$person) {
            return false;
        }

        return [
            'user_id'   => $personUserId,
            'full_name' => $person->first_name . ' ' . $person->last_name,
            'email'     => $person->user_email
        ];
    }

    public function getUnknownCustomerData($authorId): array
    {
        return [
            'user_id'   => 0,
            'full_name' => 'Unknown User',
            'email'     => 'unknown-' . $authorId . '@example.com',
        ];
    }
}
