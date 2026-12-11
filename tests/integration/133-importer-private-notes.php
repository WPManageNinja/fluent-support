<?php
/**
 * Help Scout and Zendesk private notes import as notes, never as replies the
 * customer sees in the portal (which shows only `response` rows and the ticket
 * body). Help Scout drafts and other unpublished threads are left out.
 *
 * A 429 from Help Scout never waits on the server (a web request would hit the
 * host's time limit): the page keeps what it fetched and answers rate_limited
 * with retry_after, and the same page runs again without re-fetching the
 * tickets it already imported.
 *
 * Neither service is called: pre_http_request answers for both. The Zendesk
 * importer checks that its host resolves to a public IP, so that case skips
 * when the lab has no DNS.
 *
 * Imported tickets carry the fixture marker in their title and are adopted
 * for cleanup; the people, origin meta and migration options are removed in
 * the finally.
 */

use FluentSupport\App\Models\Attachment;
use FluentSupport\App\Models\Conversation;
use FluentSupport\App\Models\Meta;
use FluentSupport\App\Models\Person;
use FluentSupport\App\Models\Ticket;
use FluentSupport\App\Modules\TicketImport\Importers\HelpScoutTickets;
use FluentSupport\App\Modules\TicketImport\Importers\ZendeskTickets;

return function () {

    $marker = FsFactory::marker();
    $customerEmail = strtolower($marker) . '-import-customer@example.invalid';
    $agentEmail = strtolower($marker) . '-import-agent@example.invalid';
    $hsOrigin = (int) (time() % 100000000) + 8100000;
    $zdOrigin = $hsOrigin + 1;

    $json = function ($data, $code = 200, $headers = []) {
        return ['headers' => $headers, 'body' => wp_json_encode($data), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
    };

    // ---- Help Scout: threads come newest first, as the API sends them.
    $customer = ['first' => 'Hs', 'last' => 'Customer', 'email' => $customerEmail, 'type' => 'customer'];
    $agent = ['first' => 'Hs', 'last' => 'Agent', 'email' => $agentEmail, 'type' => 'user'];
    $thread = function ($id, $type, $body, $by, $at, $state = 'published') {
        return ['id' => $id, 'type' => $type, 'state' => $state, 'body' => $body, 'createdBy' => $by, 'createdAt' => $at, '_embedded' => ['attachments' => []]];
    };
    $hsConversation = [
        'id'        => $hsOrigin,
        'subject'   => 'Refund question [' . $marker . ']',
        'preview'   => 'PRIVATE preview text',
        'status'    => 'active',
        'threads'   => 6,
        'createdAt' => '2024-04-01T09:00:00Z',
        'primaryCustomer' => $customer,
        '_embedded' => ['threads' => [
            $thread(7, 'reply', '<p>Draft reply never sent</p>', $agent, '2024-04-01T13:00:00Z', 'draft'),
            $thread(6, 'forwardparent', '<p>Forwarded to billing, PRIVATE</p>', $agent, '2024-04-01T12:30:00Z'),
            $thread(5, 'note', '<p>PRIVATE: card was declined twice</p>', $agent, '2024-04-01T12:00:00Z'),
            $thread(4, 'customer', '<p>Any news?</p>', $customer, '2024-04-01T11:00:00Z'),
            $thread(3, 'reply', '<p>We are checking</p>', $agent, '2024-04-01T10:00:00Z'),
            ['id' => 2, 'type' => 'lineitem', 'state' => 'published', 'action' => ['text' => 'Assigned to Hs Agent'], 'createdBy' => $agent, 'createdAt' => '2024-04-01T09:30:00Z'],
            $thread(1, 'customer', '<p>I want a refund</p>', $customer, '2024-04-01T09:00:00Z'),
            $thread(0, 'note', '<p>PRIVATE: older note before the first message</p>', $agent, '2024-04-01T08:55:00Z'),
        ]],
    ];

    $hsSecond = $hsOrigin + 2;
    $hsNotesOnly = $hsOrigin + 3;
    $hs = ['ids' => [$hsOrigin], 'limit' => [], 'requests' => [], 'page' => null, 'raw' => null];
    $fakeHelpScout = function ($pre, $args, $url) use ($json, $hsConversation, $hsOrigin, $hsSecond, $hsNotesOnly, $customer, $agent, $marker, &$hs) {
        if (strpos($url, 'https://api.helpscout.net/v2/') !== 0) {
            return $pre;
        }
        $path = substr($url, strlen('https://api.helpscout.net/v2/'));
        $key = strpos($path, 'conversations?mailbox=') === 0 ? 'list' : (int) substr($path, strlen('conversations/'));
        $hs['requests'][] = $key;

        if (!empty($hs['limit'][$key])) {
            $hs['limit'][$key]--;
            return $json(['message' => 'Too many requests'], 429, ['x-ratelimit-retry-after' => '3']);
        }
        if ($key === 'list') {
            if ($hs['raw'] !== null) {
                return ['headers' => [], 'body' => $hs['raw'], 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
            }
            return $json([
                '_embedded' => ['conversations' => array_map(function ($id) { return ['id' => $id]; }, $hs['ids'])],
                'page'      => $hs['page'] ?: ['size' => 25, 'totalElements' => count($hs['ids']), 'totalPages' => 1, 'number' => 1],
            ]);
        }
        if ($key === $hsNotesOnly) {
            return $json(['id' => $hsNotesOnly, 'subject' => 'Notes only [' . $marker . ']', 'status' => 'active', 'threads' => 3, 'createdAt' => '2024-04-03T09:00:00Z', 'primaryCustomer' => $customer,
                '_embedded' => ['threads' => [
                    ['id' => 3, 'type' => 'reply', 'state' => 'draft', 'body' => '<p>Draft</p>', 'createdBy' => $agent, 'createdAt' => '2024-04-03T11:00:00Z'],
                    ['id' => 2, 'type' => 'note', 'state' => 'published', 'body' => '<p>PRIVATE note</p>', 'createdBy' => $agent, 'createdAt' => '2024-04-03T10:00:00Z'],
                    ['id' => 1, 'type' => 'customer', 'state' => 'published', 'body' => '<p>Opening</p>', 'createdBy' => $customer, 'createdAt' => '2024-04-03T09:00:00Z'],
                ]]]);
        }
        if ($key === $hsOrigin) {
            return $json($hsConversation);
        }
        if ($key === $hsSecond) {
            return $json(['id' => $hsSecond, 'subject' => 'Second [' . $marker . ']', 'status' => 'active', 'threads' => 1, 'createdAt' => '2024-04-02T09:00:00Z', 'primaryCustomer' => $customer,
                '_embedded' => ['threads' => [['id' => 1, 'type' => 'customer', 'state' => 'published', 'body' => '<p>Second ticket</p>', 'createdBy' => $customer, 'createdAt' => '2024-04-02T09:00:00Z']]]]);
        }
        return $json([], 404);
    };

    $helpScout = function () {
        $importer = new HelpScoutTickets();
        $importer->setAccessToken('fake-token');
        $importer->setMailboxId(4242);
        return $importer;
    };

    $types = function (Ticket $ticket) {
        return Conversation::where('ticket_id', $ticket->id)->orderBy('id', 'ASC')->get()->map(function ($row) {
            return $row->conversation_type . ': ' . trim(wp_strip_all_tags($row->content));
        })->toArray();
    };

    $findTicket = function ($handler, $originId) {
        $ticketId = (int) Meta::where('object_type', 'ticket_meta')->where('key', '_' . $handler . '_origin_id')->where('value', $originId)->value('object_id');
        return $ticketId ? Ticket::find($ticketId) : null;
    };

    $originalHs = [get_option('_fs_migrate_helpscout'), Meta::where('object_type', '_fs_helpscout_migration_info')->get()->toArray()];
    $originalZd = [get_option('_fs_migrate_zendesk'), get_option('_fs_zendesk_total_tickets'), Meta::where('object_type', '_fs_zendesk_migration_info')->get()->toArray()];

    add_filter('pre_http_request', $fakeHelpScout, 10, 3);

    try {
        FsTest::case('helpscout_private_notes_import_as_notes_and_drafts_are_left_out', function () use ($helpScout, $findTicket, $types, $hsOrigin, $marker, &$hs) {
            $hs['ids'] = [$hsOrigin];
            $hs['limit'] = [];

            $result = $helpScout()->doMigration(1, 'helpscout');
            FsTest::assertSame(1, count($result['insert_ids'] ?? []), 'one ticket imported');
            FsTest::assert(empty($result['rate_limited']), 'not rate limited');

            $ticket = $findTicket('helpscout', $hsOrigin);
            FsTest::assert($ticket instanceof Ticket, 'ticket imported with its origin id');
            if (!$ticket instanceof Ticket) {
                return;
            }
            FsFactory::adoptRestTicket($ticket);

            // Business rule: a Help Scout note is private; the customer must never see it.
            FsTest::assertSame('<p>I want a refund</p>', trim((string) $ticket->content), 'the body is the first thread the customer saw, not the older note');
            FsTest::assertSame([
                'note: PRIVATE: older note before the first message',
                'internal_info: Assigned to Hs Agent',
                'response: We are checking',
                'response: Any news?',
                'note: PRIVATE: card was declined twice',
                'note: Forwarded to billing, PRIVATE',
            ], $types($ticket), 'thread types in order, draft left out');

            $portalVisible = Conversation::where('ticket_id', $ticket->id)
                ->filterByType(['response', 'ticket_merge_activity', 'ticket_split_activity'])
                ->pluck('content')->toArray();
            FsTest::assert(strpos($ticket->content . implode('', $portalVisible), 'PRIVATE') === false, 'nothing private reaches what the portal shows');

            FsTest::assertSame(2, (int) $ticket->response_count, 'notes are not counted as responses');
            FsTest::assertSame(wp_date('Y-m-d H:i:s', strtotime('2024-04-01T10:00:00Z')), (string) $ticket->last_agent_response, 'a note is not the last agent response');
        });

        FsTest::case('helpscout_thread_types_outside_the_allow_list_stay_private', function () {
            $map = [];
            foreach (['customer', 'reply', 'message', 'chat', 'beaconchat', 'note', 'phone', 'forwardchild', 'lineitem', 'something-new'] as $type) {
                $map[$type] = HelpScoutTickets::threadConversationType(['type' => $type, 'state' => 'published']);
            }
            FsTest::assertSame([
                'customer' => 'response', 'reply' => 'response', 'message' => 'response', 'chat' => 'response', 'beaconchat' => 'response',
                'note' => 'note', 'phone' => 'note', 'forwardchild' => 'note', 'lineitem' => 'internal_info', 'something-new' => 'note',
            ], $map, 'type map');

            foreach (['draft', 'underReview', 'hidden'] as $state) {
                FsTest::assertSame(null, HelpScoutTickets::threadConversationType(['type' => 'reply', 'state' => $state]), $state . ' is left out');
            }
        });

        FsTest::case('helpscout_rate_limit_on_the_list_hands_the_wait_to_the_caller', function () use ($helpScout, &$hs) {
            $hs['ids'] = [];
            $hs['limit'] = ['list' => 1];
            $hs['requests'] = [];

            $started = microtime(true);
            $result = $helpScout()->doMigration(4, 'helpscout');

            FsTest::assert(microtime(true) - $started < 2, 'the server did not wait');
            FsTest::assertSame(true, $result['rate_limited'] ?? null, 'rate_limited');
            FsTest::assertSame(3, $result['retry_after'] ?? null, 'retry_after is what Help Scout asked for');
            FsTest::assertSame(4, $result['next_page'] ?? null, 'the same page runs again');
            FsTest::assertSame(true, $result['has_more'] ?? null, 'has_more');
            FsTest::assertSame(['list'], $hs['requests'], 'one request, no retry on the server');

            $saved = \FluentSupport\App\Services\Helper::safeUnserialize(Meta::where('object_type', '_fs_helpscout_migration_info')->value('value'), []);
            FsTest::assertSame(4, (int) ($saved['next_page'] ?? 0), 'resume point saved at the same page');
        });

        FsTest::case('helpscout_rate_limit_mid_page_keeps_what_it_fetched_and_the_rerun_skips_it', function () use ($helpScout, $findTicket, $hsOrigin, $hsSecond, &$hs) {
            // The first conversation is already imported by the first case.
            $third = $hsSecond;
            $hs['ids'] = [$hsOrigin, $third];
            $hs['limit'] = [$third => 1];
            $hs['requests'] = [];

            $first = $helpScout()->doMigration(1, 'helpscout');
            FsTest::assertSame(true, $first['rate_limited'] ?? null, 'rate limited on the second conversation');
            FsTest::assertSame(0, count($first['insert_ids'] ?? []), 'nothing new before the limit');
            FsTest::assertSame(['list', $third], $hs['requests'], 'the imported conversation is not fetched again');

            $hs['requests'] = [];
            $again = $helpScout()->doMigration((int) $first['next_page'], 'helpscout');
            FsTest::assert(empty($again['rate_limited']), 'the re-run is not rate limited');
            FsTest::assertSame(1, count($again['insert_ids'] ?? []), 'the re-run imports the rest');
            FsTest::assertSame(false, $again['has_more'] ?? null, 'done');
            FsTest::assertSame(100, $again['completed'] ?? null, 'completed counts the skipped ticket');

            $ticket = $findTicket('helpscout', $third);
            FsTest::assert($ticket instanceof Ticket, 'second ticket imported');
            if ($ticket instanceof Ticket) {
                FsFactory::adoptRestTicket($ticket);
            }
        });

        FsTest::case('helpscout_notes_only_ticket_has_zero_responses', function () use ($helpScout, $findTicket, $hsNotesOnly, &$hs) {
            $hs['ids'] = [$hsNotesOnly];
            $hs['limit'] = [];
            $hs['page'] = null;

            $helpScout()->doMigration(1, 'helpscout');

            $ticket = $findTicket('helpscout', $hsNotesOnly);
            FsTest::assert($ticket instanceof Ticket, 'ticket imported');
            if (!$ticket instanceof Ticket) {
                return;
            }
            FsFactory::adoptRestTicket($ticket);
            FsTest::assertSame(0, (int) $ticket->response_count, 'Help Scout says 3 threads; none after the opening is a response');
        });

        FsTest::case('helpscout_progress_uses_help_scouts_page_size', function () use ($helpScout, $hsNotesOnly, &$hs) {
            // Page 2 of 2 with 50 per page: the ticket on it is already imported, so 51 of 51 are done.
            $hs['ids'] = [$hsNotesOnly];
            $hs['limit'] = [];
            $hs['page'] = ['size' => 50, 'totalElements' => 51, 'totalPages' => 2, 'number' => 2];

            $result = $helpScout()->doMigration(2, 'helpscout');
            $hs['page'] = null;

            FsTest::assertSame(100, $result['completed'] ?? null, 'completed');
            FsTest::assertSame(0, $result['remaining'] ?? null, 'remaining');
        });

        FsTest::case('helpscout_invalid_list_answer_stops_without_reporting_success', function () use ($helpScout, &$hs) {
            $before = get_option('_fs_migrate_helpscout');
            $paging = ['size' => 25, 'totalElements' => 60, 'totalPages' => 3, 'number' => 3];
            foreach ([
                'not json'               => '<html>Bad gateway</html>',
                'no paging'              => wp_json_encode(['_embedded' => ['conversations' => []]]),
                'no conversations'       => wp_json_encode(['page' => $paging]),
                'empty page in range'    => wp_json_encode(['_embedded' => ['conversations' => []], 'page' => $paging]),
                'another page'           => wp_json_encode(['_embedded' => ['conversations' => [['id' => 1]]], 'page' => ['number' => 1] + $paging]),
                'conversation without id' => wp_json_encode(['_embedded' => ['conversations' => [['subject' => 'x']]], 'page' => $paging]),
                'paging not numbers'     => wp_json_encode(['_embedded' => ['conversations' => [['id' => 1]]], 'page' => ['totalPages' => 'three'] + $paging]),
            ] as $label => $body) {
                $hs['raw'] = $body;
                $message = '';
                try {
                    $helpScout()->doMigration(3, 'helpscout');
                } catch (\Exception $e) {
                    $message = $e->getMessage();
                }
                FsTest::assert($message !== '', $label . ': the import stops with an error');
            }
            $hs['raw'] = null;
            FsTest::assertSame($before, get_option('_fs_migrate_helpscout'), 'not recorded as finished');

            // A page past the end may be empty: the mailbox has fewer pages than when the import started.
            FsTest::assertSame([], HelpScoutTickets::conversationsOnPage(['_embedded' => ['conversations' => []], 'page' => ['size' => 25, 'totalElements' => 20, 'totalPages' => 1, 'number' => 2]], 2), 'page past the end');
        });

        FsTest::case('helpscout_retry_after_is_passed_on_in_full', function () {
            FsTest::assertSame(120, HelpScoutTickets::retryAfterSeconds('120', ''), 'over a minute is not cut short');
            FsTest::assertSame(30, HelpScoutTickets::retryAfterSeconds('', '30'), 'Retry-After seconds');
            $fromDate = HelpScoutTickets::retryAfterSeconds('', gmdate('D, d M Y H:i:s', time() + 90) . ' GMT');
            FsTest::assert($fromDate >= 88 && $fromDate <= 90, 'Retry-After HTTP date, got ' . $fromDate);
            FsTest::assertSame(10, HelpScoutTickets::retryAfterSeconds('', ''), 'no header');
        });

        FsTest::case('zendesk_internal_notes_import_as_notes', function () use ($json, $findTicket, $types, $zdOrigin, $marker, $customerEmail, $agentEmail) {
            $domain = 'https://fstest.zendesk.com';
            if (gethostbyname('fstest.zendesk.com') === 'fstest.zendesk.com') {
                FsTest::skip('no DNS in the lab; the importer only accepts hosts that resolve');
            }

            $users = [
                ['id' => 601, 'name' => 'Zd Customer', 'email' => $customerEmail, 'role' => 'end-user'],
                ['id' => 602, 'name' => 'Zd Agent', 'email' => $agentEmail, 'role' => 'agent'],
            ];
            $comment = function ($id, $author, $body, $public, $at, $attachments = []) {
                return ['id' => $id, 'author_id' => $author, 'body' => $body, 'html_body' => $body, 'public' => $public, 'created_at' => $at, 'attachments' => $attachments];
            };
            // A private note and a public reply each attach a different file named invoice.txt.
            $invoice = function ($id) use ($domain) {
                return ['id' => $id, 'file_name' => 'invoice.txt', 'content_url' => $domain . '/attachments/token/' . $id . '/invoice.txt', 'content_type' => 'text/plain'];
            };
            $files = [9001 => 'PRIVATE invoice: customer owes 900', 9002 => 'Public invoice, corrected'];
            $tickets = [
                // Opened by an agent with an internal note: its body must not become the ticket body.
                ['id' => $zdOrigin, 'subject' => 'Opened privately [' . $marker . ']', 'description' => 'PRIVATE opening note', 'status' => 'open', 'priority' => 'normal', 'requester_id' => 601, 'created_at' => '2024-05-01T09:00:00Z', 'updated_at' => '2024-05-01T11:00:00Z'],
                ['id' => $zdOrigin + 1, 'subject' => 'Billing [' . $marker . ']', 'description' => 'My invoice is wrong', 'status' => 'open', 'priority' => 'normal', 'requester_id' => 601, 'created_at' => '2024-05-01T09:00:00Z', 'updated_at' => '2024-05-01T11:00:00Z'],
                // Zendesk answers with no comments for this one: nothing says whether its description was private.
                ['id' => $zdOrigin + 2, 'subject' => 'No comments [' . $marker . ']', 'description' => 'PRIVATE description nobody may see', 'status' => 'open', 'priority' => 'normal', 'requester_id' => 601, 'created_at' => '2024-05-01T09:00:00Z', 'updated_at' => '2024-05-01T09:00:00Z'],
            ];
            $comments = [
                $zdOrigin => [
                    $comment(1, 602, 'PRIVATE opening note', false, '2024-05-01T09:00:00Z'),
                    $comment(2, 602, 'Hello, we noticed an issue', true, '2024-05-01T09:10:00Z'),
                ],
                $zdOrigin + 1 => [
                    $comment(3, 601, 'My invoice is wrong', true, '2024-05-01T09:00:00Z'),
                    $comment(4, 602, 'PRIVATE: customer owes us money', false, '2024-05-01T10:00:00Z', [$invoice(9001)]),
                    $comment(5, 602, 'We fixed the invoice', true, '2024-05-01T11:00:00Z', [$invoice(9002)]),
                ],
            ];

            $fakeZendesk = function ($pre, $args, $url) use ($json, $domain, $tickets, $comments, $users, $customerEmail, $files) {
                if (strpos($url, $domain) !== 0) {
                    return $pre;
                }
                if (preg_match('#/attachments/token/(\d+)/#', $url, $m)) {
                    return ['headers' => ['content-type' => 'text/plain'], 'body' => $files[(int) $m[1]], 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
                }
                if (strpos($url, '/api/v2/tickets/count.json') !== false) {
                    return $json(['count' => ['value' => count($tickets)]]);
                }
                if (preg_match('#/api/v2/tickets/(\d+)/comments\.json#', $url, $m)) {
                    return $json(['comments' => $comments[(int) $m[1]] ?? [], 'users' => $users]);
                }
                if (strpos($url, '/api/v2/tickets?') !== false) {
                    return $json(['tickets' => $tickets, 'meta' => ['has_more' => false]]);
                }
                if (strpos($url, '/api/v2/users/601.json') !== false) {
                    return $json(['user' => ['name' => 'Zd Customer', 'email' => $customerEmail]]);
                }
                return $json([], 404);
            };

            // The import must lay down the deny rule itself, even on a site with no upload yet.
            $htaccess = wp_upload_dir()['basedir'] . '/' . FLUENT_SUPPORT_UPLOAD_DIR . '/.htaccess';
            $index = dirname($htaccess) . '/index.html';
            $saved = [file_exists($htaccess) ? file_get_contents($htaccess) : null, file_exists($index)];
            @unlink($htaccess);
            @unlink($index);

            add_filter('pre_http_request', $fakeZendesk, 10, 3);
            try {
                $zendesk = new ZendeskTickets();
                $zendesk->setDomain($domain);
                $zendesk->setEmail('agent@example.invalid');
                $zendesk->setAccessToken('fake-token');
                $zendesk->doMigration(1, 'zendesk');
            } finally {
                remove_filter('pre_http_request', $fakeZendesk, 10);
                $protected = file_exists($htaccess) && trim(file_get_contents($htaccess)) === 'deny from all';
                if ($saved[0] !== null) {
                    file_put_contents($htaccess, $saved[0]);
                }
                if ($saved[1] && !file_exists($index)) {
                    file_put_contents($index, '');
                }
            }
            FsTest::assert($protected, 'the import wrote the uploads deny rule');

            $opened = $findTicket('zendesk', $zdOrigin);
            $billing = $findTicket('zendesk', $zdOrigin + 1);
            FsTest::assert($opened instanceof Ticket && $billing instanceof Ticket, 'both tickets imported');
            if (!$opened instanceof Ticket || !$billing instanceof Ticket) {
                return;
            }
            FsFactory::adoptRestTicket($opened);
            FsFactory::adoptRestTicket($billing);

            FsTest::assertSame(null, $findTicket('zendesk', $zdOrigin + 2), 'a ticket whose comments did not come back is skipped, not imported with its description as the body');
            FsTest::assertSame(0, (int) Ticket::where('content', 'LIKE', '%PRIVATE description nobody may see%')->count(), 'its description is in no ticket');

            FsTest::assert(strpos((string) $opened->content, 'PRIVATE') === false, 'a private opening comment is not the ticket body, got: ' . $opened->content);
            FsTest::assertSame(['note: PRIVATE opening note', 'response: Hello, we noticed an issue'], $types($opened), 'private opening comment kept as a note');
            FsTest::assertSame(['note: PRIVATE: customer owes us money', 'response: We fixed the invoice'], $types($billing), 'internal comment is a note');
            FsTest::assertSame(1, (int) $billing->response_count, 'the note is not counted');

            $fileOf = function ($type) use ($billing) {
                $conversationId = Conversation::where('ticket_id', $billing->id)->where('conversation_type', $type)->value('id');
                $path = (string) Attachment::where('conversation_id', $conversationId)->value('file_path');
                return [$path, $path && file_exists($path) ? file_get_contents($path) : null];
            };
            [$notePath, $noteBody] = $fileOf('note');
            [$replyPath, $replyBody] = $fileOf('response');
            FsTest::assertSame('Public invoice, corrected', $replyBody, 'the public reply links its own invoice.txt');
            FsTest::assertSame('PRIVATE invoice: customer owes 900', $noteBody, 'the note keeps its own invoice.txt');
            FsTest::assert($notePath !== $replyPath, 'two files, not one shared by name');
            foreach ([$notePath, $replyPath] as $path) {
                FsTest::assert((bool) preg_match('/^fluent_support-[0-9a-f]{32}___invoice\.txt$/', basename($path)), 'stored like a regular upload, got ' . basename($path));
            }
            FsTest::assertSame(
                ZendeskTickets::attachmentTarget('zendesk-ticket-1', 9001, 'invoice.txt'),
                ZendeskTickets::attachmentTarget('zendesk-ticket-1', 9001, 'invoice.txt'),
                'the same attachment gets the same name on a re-import'
            );
        });
    } finally {
        remove_filter('pre_http_request', $fakeHelpScout, 10);

        $ticketIds = Meta::where('object_type', 'ticket_meta')
            ->where(function ($q) use ($hsOrigin, $zdOrigin) {
                $q->where(function ($q) use ($hsOrigin) {
                    $q->where('key', '_helpscout_origin_id')->whereIn('value', [$hsOrigin, $hsOrigin + 2, $hsOrigin + 3]);
                })->orWhere(function ($q) use ($zdOrigin) {
                    $q->where('key', '_zendesk_origin_id')->whereIn('value', [$zdOrigin, $zdOrigin + 1, $zdOrigin + 2]);
                });
            })->pluck('object_id')->toArray();
        if ($ticketIds) {
            foreach (Attachment::whereIn('ticket_id', $ticketIds)->pluck('file_path')->toArray() as $path) {
                if ($path && strpos($path, '-ticket-') !== false && file_exists($path)) {
                    @unlink($path);
                    @rmdir(dirname($path)); // Only when empty.
                }
            }
            Attachment::whereIn('ticket_id', $ticketIds)->delete();
            Conversation::whereIn('ticket_id', $ticketIds)->delete();
            Meta::where('object_type', 'ticket_meta')->whereIn('object_id', $ticketIds)->delete();
        }
        Person::whereIn('email', [$customerEmail, $agentEmail])->delete();

        $restore = function ($option, $value) {
            $value === false ? delete_option($option) : update_option($option, $value, 'no');
        };
        $restore('_fs_migrate_helpscout', $originalHs[0]);
        $restore('_fs_migrate_zendesk', $originalZd[0]);
        $restore('_fs_zendesk_total_tickets', $originalZd[1]);
        foreach (['_fs_helpscout_migration_info' => $originalHs[1], '_fs_zendesk_migration_info' => $originalZd[2]] as $type => $rows) {
            Meta::where('object_type', $type)->delete();
            foreach ($rows as $row) {
                unset($row['id']);
                Meta::insert($row);
            }
        }
    }
};
