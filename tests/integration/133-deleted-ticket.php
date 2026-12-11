<?php
/**
 * Every agent and portal endpoint answers a deleted ticket with 404 and a plain
 * message: never a class name, a PHP notice, a database error or a new row.
 */

use FluentSupport\App\Hooks\Handlers\ExternalPages;
use FluentSupport\App\Http\Controllers\UploaderController;
use FluentSupport\App\Models\Customer;
use FluentSupport\App\Models\Meta;
use FluentSupport\App\Models\Ticket;
use FluentSupport\App\Services\Tickets\TicketService;
use FluentSupport\Framework\Http\Request\Request;
use FluentSupport\Framework\Validator\ValidationException;

return function () {

    $adminId = get_current_user_id();
    $marker = FsFactory::marker();

    // Deleted the way the app does it, with a reply on it.
    $delete = function ($ticket) {
        FsFactory::conversation($ticket);
        (new TicketService())->deleteTicket(Ticket::find($ticket->id));
        FsTest::assert(!Ticket::find($ticket->id), 'the ticket is gone');
    };

    $assertGone = function ($result, $label, $message = 'This ticket no longer exists.') {
        FsTest::assertSame('', $result['db_error'], $label . ' db error');
        FsTest::assertSame(404, (int) $result['status'], $label . ' status');
        FsTest::assertSame($message, $result['data']['message'] ?? null, $label . ' message');
        // The apps show the not-found page on this code only. A refused signed link is
        // answered by the permission callback, which can't send it.
        if (strpos($label, 'signed link') === false) {
            FsTest::assertSame('fs_ticket_not_found', $result['data']['code'] ?? null, $label . ' code');
        }
    };

    FsTest::case('agent endpoints answer a deleted ticket with 404', function () use ($delete, $assertGone) {
        $ticket = FsFactory::ticket();
        $delete($ticket);
        $base = 'tickets/' . $ticket->id;
        $reply = ['content' => '<p>Late</p>', 'conversation_type' => 'response', 'force_send' => 'yes'];

        $requests = [
            ['GET', $base, []],
            ['GET', $base . '/widgets', []],
            ['GET', $base . '/mentionable-agents', []],
            ['GET', $base . '/live_activity', []],
            ['DELETE', $base . '/live_activity', []],
            ['GET', $base . '/draft', []],
            ['POST', $base . '/draft', ['content' => '<p>Draft</p>']],
            ['POST', $base . '/responses', $reply],
            ['PUT', $base . '/responses/1', ['content' => '<p>Edit</p>']],
            ['DELETE', $base . '/responses/1', []],
            ['PUT', $base . '/approve_draft_response/1', ['content' => '<p>Ok</p>']],
            ['PUT', $base . '/property', ['prop_name' => 'title', 'prop_value' => 'New']],
            ['PUT', $base . '/content', ['content' => '<p>New</p>']],
            ['POST', $base . '/tags', ['tag_id' => 1]],
            ['DELETE', $base . '/tags/1', []],
            ['POST', $base . '/close', []],
            ['POST', $base . '/re-open', []],
            ['PUT', $base . '/change-customer', ['customer' => 1]],
            ['DELETE', $base . '/delete', []],
            ['GET', 'widgets', ['filter' => 'ticket_sidebar', 'data' => ['ticket_id' => $ticket->id]]],
        ];

        if (defined('FLUENTSUPPORTPRO')) {
            $requests[] = ['GET', $base . '/custom-data', []];
        }

        foreach ($requests as list($method, $route, $params)) {
            $assertGone(FsTest::rest($method, $route, $params), $method . ' ' . $route);
        }

        FsTest::assertSame(0, Meta::where('object_id', $ticket->id)->whereIn('object_type', ['ticket_meta', '_fs_auto_draft'])->count(), 'no rows left for the deleted ticket');
    });

    FsTest::case('a missing record that is not a ticket never names its model', function () {
        $ticket = FsFactory::ticket();
        $result = FsTest::rest('DELETE', 'tickets/' . $ticket->id . '/responses/999999999');

        FsTest::assertSame(404, (int) $result['status'], 'status');
        FsTest::assert(!isset($result['data']['code']), 'not marked as a missing ticket');
        FsTest::assertSame('The requested item was not found.', $result['data']['message'] ?? null, 'message');
    });

    // Runs the uploader with a file; returns its HTTP status and body, or 'passed' once it
    // reaches file validation (the fixture is no real upload).
    $upload = function (array $params) {
        $app = \FluentSupport\App\App::getInstance();
        if ($app->bound('wprestrequest')) {
            $app->forgetInstance('wprestrequest');
        }

        $tmp = wp_tempnam('fs-deleted-ticket');
        file_put_contents($tmp, 'fixture');
        $_FILES = ['file' => ['name' => 'fixture.txt', 'type' => 'text/plain', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 7]];

        $hook = $app->config->get('app.hook_prefix') . 'handle_exception';
        $rethrow = function ($e) {
            throw $e;
        };
        add_action($hook, $rethrow, 1);

        try {
            $response = (new UploaderController())->uploadTicketFiles(new Request($app, [], $params));
            return $response instanceof WP_REST_Response ? [$response->get_status(), (array) $response->get_data()] : [200, (array) $response];
        } catch (ValidationException $e) {
            $errors = (array) $e->errors();
            return isset($errors['message']) ? [(int) $e->getCode(), $errors] : 'passed';
        } finally {
            remove_action($hook, $rethrow, 1);
            $_FILES = [];
            wp_delete_file($tmp);
        }
    };

    FsTest::case('an agent upload to a deleted ticket is refused with 404 and the code', function () use ($delete, $upload) {
        $ticket = FsFactory::ticket();
        $delete($ticket);

        $result = $upload(['ticket_id' => $ticket->id]);

        FsTest::assertSame([404, 'fs_ticket_not_found'], [$result[0] ?? null, $result[1]['code'] ?? null], 'agent upload');
    });

    FsTest::case('an on_behalf upload keeps the code', function () use ($upload) {
        $customer = FsFactory::customer();
        $result = $upload(['ticket_id' => 999999999, 'on_behalf' => ['email' => $customer->email]]);

        FsTest::assertSame([404, 'fs_ticket_not_found'], [$result[0] ?? null, $result[1]['code'] ?? null], 'on_behalf upload');
    });

    FsTest::case('bulk actions skip a deleted ticket and still change the rest', function () use ($delete) {
        $gone = FsFactory::ticket();
        $kept = FsFactory::ticket(['status' => 'active']);
        $delete($gone);

        $result = FsTest::rest('POST', 'tickets/bulk-actions', ['bulk_action' => 'close_tickets', 'ticket_ids' => [$gone->id, $kept->id]]);

        FsTest::assertHealthy($result, 'bulk close');
        FsTest::assertSame('closed', Ticket::find($kept->id)->status, 'the other ticket is closed');
    });

    $userId = wp_insert_user([
        'user_login' => substr($marker . '-deleted-owner', 0, 60),
        'user_email' => $marker . '-deleted-owner@example.invalid',
        'user_pass'  => wp_generate_password(20),
        'role'       => 'subscriber',
    ]);

    if (is_wp_error($userId)) {
        throw new RuntimeException('Could not create portal user: ' . $userId->get_error_message());
    }

    try {
        $owner = FsFactory::customer(['user_id' => $userId, 'email' => $marker . '-deleted-owner@example.invalid']);

        FsTest::case('portal endpoints answer a deleted ticket like one the customer may not see', function () use ($owner, $userId, $adminId, $delete, $assertGone) {
            $ticket = FsFactory::ticket(['customer_id' => $owner->id]);
            $foreign = FsFactory::ticket(['privacy' => 'private']);
            $row = Ticket::find($ticket->id);
            $number = $row->serial_number;
            $hash = $row->hash;
            $message = 'This ticket no longer exists or you do not have access to it.';

            wp_set_current_user($userId);
            try {
                FsTest::assertHealthy(FsTest::rest('GET', 'customer-portal/tickets/' . $number), 'opens before the delete');
                wp_set_current_user($adminId);
                $delete($ticket);
                wp_set_current_user($userId);

                $base = 'customer-portal/tickets/' . $number;
                foreach ([
                    ['GET', $base, []],
                    ['GET', $base, ['intended_ticket_hash' => $hash]],
                    ['POST', $base . '/responses', ['content' => '<p>Late</p>']],
                    ['POST', $base . '/close', []],
                    ['POST', $base . '/re-open', []],
                    ['POST', $base . '/agent-feedback', ['approval_status' => 'like', 'conversation_id' => 1]],
                    ['GET', 'customer-portal/tickets/' . Ticket::find($foreign->id)->serial_number, []],
                ] as list($method, $route, $params)) {
                    $assertGone(FsTest::rest($method, $route, $params), (isset($params['intended_ticket_hash']) ? 'signed link ' : '') . $method . ' ' . $route, $message);
                }
            } finally {
                wp_set_current_user($adminId);
            }
        });

        FsTest::case('a portal upload reaches only the customer\'s own existing ticket', function () use ($owner, $userId, $adminId, $delete, $upload) {
            // Serials default to the row id. Force them apart so an id can't pass for a number.
            $serial = 900000 + wp_rand(1, 40000);
            $own = FsFactory::ticket(['customer_id' => $owner->id, 'serial_number' => $serial]);
            $gone = FsFactory::ticket(['customer_id' => $owner->id, 'serial_number' => $serial + 50000]);
            $foreign = FsFactory::ticket(['privacy' => 'private']);
            $number = function ($ticket) {
                return (int) Ticket::find($ticket->id)->serial_number;
            };
            $ownNumber = $number($own);
            $goneNumber = $number($gone);
            $foreignNumber = $number($foreign);
            $ownHash = Ticket::find($own->id)->hash;
            FsTest::assert($ownNumber !== (int) $own->id, 'fixture number differs from the row id');
            $delete($gone);

            wp_set_current_user($userId);
            try {
                FsTest::assertSame('passed', $upload(['ticket_id' => $ownNumber]), 'own ticket');
                FsTest::assertSame('passed', $upload([]), 'no ticket yet');
                FsTest::assertSame('passed', $upload(['ticket_id' => 'undefined']), 'no ticket yet, as the editor sends it');
                $refused = $upload(['ticket_id' => $goneNumber]);
                FsTest::assertSame([404, 'fs_ticket_not_found'], [$refused[0] ?? null, $refused[1]['code'] ?? null], 'deleted ticket');
                FsTest::assertSame($refused, $upload(['ticket_id' => $foreignNumber]), 'someone else\'s ticket gets the same answer');
            } finally {
                wp_set_current_user(0);
            }

            try {
                FsTest::assertSame('passed', $upload(['ticket_id' => $ownNumber, 'intended_ticket_hash' => $ownHash]), 'signed link, logged out');
            } finally {
                wp_set_current_user($adminId);
            }
        });

        FsTest::case('a blocked customer cannot upload to their own ticket', function () use ($owner, $userId, $adminId, $upload) {
            $ticket = FsFactory::ticket(['customer_id' => $owner->id]);
            $number = (int) Ticket::find($ticket->id)->serial_number;
            $status = Customer::find($owner->id)->status;

            Customer::where('id', $owner->id)->update(['status' => 'inactive']);
            wp_set_current_user($userId);
            try {
                $result = $upload(['ticket_id' => $number]);
            } finally {
                wp_set_current_user($adminId);
                Customer::where('id', $owner->id)->update(['status' => $status]);
            }

            FsTest::assertSame(403, $result[0] ?? null, 'status');
        });

        FsTest::case('an upload to a ticket hidden from its customer gets the same 404', function () use ($owner, $userId, $adminId, $upload) {
            $ticket = FsFactory::ticket(['customer_id' => $owner->id, 'source' => Ticket::SOURCE_AGENT_LOGGED]);
            $row = Ticket::find($ticket->id);
            FsTest::assert($row->isHiddenFromCustomer(), 'the fixture is hidden');

            wp_set_current_user($userId);
            try {
                $result = $upload(['ticket_id' => (int) $row->serial_number]);
                FsTest::assertSame($result, $upload(['ticket_id' => 999999999]), 'same answer as an unknown number');
            } finally {
                wp_set_current_user($adminId);
            }

            FsTest::assertSame(404, $result[0] ?? null, 'status');
        });

        FsTest::case('an upload from a signed link to a deleted ticket is refused with 404', function () use ($owner, $adminId, $delete) {
            $ticket = FsFactory::ticket(['customer_id' => $owner->id]);
            $row = Ticket::find($ticket->id);
            $delete($ticket);

            wp_set_current_user(0);
            try {
                $result = FsTest::rest('POST', 'ticket_file_upload', ['ticket_id' => $row->serial_number, 'intended_ticket_hash' => $row->hash]);
            } finally {
                wp_set_current_user($adminId);
            }

            FsTest::assertSame(404, (int) $result['status'], 'status');
        });

        // The harness fails the case on any PHP warning.
        foreach (['no' => 'fluent_support/response_added_by_customer', 'yes' => 'fluent_support/ticket_closed'] as $close => $hook) {
            FsTest::case('a portal reply whose hook deletes the ticket is a clean 404 (close_ticket ' . $close . ')', function () use ($owner, $userId, $adminId, $close, $hook, $assertGone) {
                $ticket = FsFactory::ticket(['customer_id' => $owner->id, 'status' => 'active']);
                $number = Ticket::find($ticket->id)->serial_number;
                $remove = function () use ($ticket) {
                    if ($row = Ticket::find($ticket->id)) {
                        (new TicketService())->deleteTicket($row);
                    }
                };

                add_action($hook, $remove, 99);
                wp_set_current_user($userId);
                try {
                    $result = FsTest::rest('POST', 'customer-portal/tickets/' . $number . '/responses', ['content' => '<p>Late</p>', 'close_ticket' => $close]);
                } finally {
                    remove_action($hook, $remove, 99);
                    wp_set_current_user($adminId);
                }

                FsTest::assert(!Ticket::find($ticket->id), 'the hook deleted the ticket');
                $assertGone($result, 'reply', 'This ticket no longer exists or you do not have access to it.');
            });
        }

        FsTest::case('an emailed ticket link to a deleted ticket is a 404 page', function () use ($owner, $delete) {
            $ticket = FsFactory::ticket(['customer_id' => $owner->id]);
            $row = Ticket::find($ticket->id);
            $delete($ticket);

            $request = $_REQUEST;
            $_REQUEST['ticket_id'] = $row->serial_number;
            $_REQUEST['support_hash'] = $row->hash;
            $seen = null;
            $handler = function () use (&$seen) {
                return function ($message, $title, $args) use (&$seen) {
                    $seen = [(int) ($args['response'] ?? 500), $message];
                    throw new RuntimeException('wp_die');
                };
            };
            add_filter('wp_die_handler', $handler);
            try {
                (new ExternalPages())->handleTicketView();
            } catch (RuntimeException $e) {
                FsTest::assertSame('wp_die', $e->getMessage(), 'ended by wp_die');
            } finally {
                remove_filter('wp_die_handler', $handler);
                $_REQUEST = $request;
            }

            FsTest::assertSame([404, 'This ticket no longer exists or you do not have access to it.'], $seen, 'link response');
        });
    } finally {
        wp_set_current_user($adminId);
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($userId);
    }
};
