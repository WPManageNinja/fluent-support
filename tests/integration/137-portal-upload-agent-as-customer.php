<?php
/**
 * A user who is both an agent and a customer uploads in the portal as the customer, as they reply
 * there: the ticket is found by its public number among their own tickets, their agent ticket access
 * does not apply, and the file counts toward the customer's quota. The admin route is unchanged.
 *
 * The controller is called directly, as in 68-portal-on-behalf-upload: a real upload never passes
 * validation outside PHP's upload handling, so 'passed' means every guard let it through.
 */

use FluentSupport\App\Http\Controllers\UploaderController;
use FluentSupport\App\Models\Attachment;
use FluentSupport\App\Models\Ticket;
use FluentSupport\App\Modules\CustomerPortal\PortalService;
use FluentSupport\App\Modules\PermissionManager;
use FluentSupport\App\Services\EmailNotification\Settings;
use FluentSupport\App\Services\Tickets\AgentTicketAccess;
use FluentSupport\Framework\Validator\ValidationException;

return function () {

    $adminId = get_current_user_id();
    $marker = FsFactory::marker();
    $maxFileUpload = intval((new Settings())->globalBusinessSettings()['max_file_upload']);

    $login = FsTest::uniq('fs-agent-customer-upload');
    $email = $marker . '-' . $login . '@example.invalid';
    $userId = wp_insert_user([
        'user_login' => $login,
        'user_pass'  => wp_generate_password(24, true, true),
        'user_email' => $email,
        'role'       => 'subscriber',
    ]);

    if (is_wp_error($userId)) {
        throw new RuntimeException('Could not create user: ' . $userId->get_error_message());
    }

    // One WP user with both records. The agent has no ticket permissions, so the agent side can't see the ticket.
    $agent = FsFactory::agent(['email' => $email, 'user_id' => $userId]);
    $customer = FsFactory::customer(['email' => $email, 'user_id' => $userId]);
    $other = FsFactory::customer(['email' => $marker . '-upload-stranger@example.invalid']);

    // Serials default to the primary key. Force them apart so an id can't pass for a serial.
    $ownTicket = FsFactory::ticket([
        'customer_id'   => $customer->id,
        'title'         => 'Agent as customer upload ' . $marker,
        'privacy'       => 'private',
        'serial_number' => 900000 + wp_rand(1, 80000),
    ]);
    $ownSerial = (int) Ticket::find($ownTicket->id)->serial_number;

    $otherTicket = FsFactory::ticket([
        'customer_id'   => $other->id,
        'privacy'       => 'private',
        'serial_number' => 900000 + wp_rand(80001, 99000),
    ]);
    $otherSerial = (int) Ticket::find($otherTicket->id)->serial_number;

    $switchTo = function ($id) {
        wp_set_current_user($id);
        PermissionManager::currentUserPermissions(false);
        AgentTicketAccess::resetCache();
    };

    $tempFiles = [];

    // Returns the refusal message, or 'passed' when file validation was reached.
    $upload = function ($method, array $params) use (&$tempFiles, $switchTo, $userId, $adminId) {
        $app = \FluentSupport\App\App::getInstance();
        // A prior REST dispatch leaves its request bound; its params would merge into ours.
        if ($app->bound('wprestrequest')) {
            $app->forgetInstance('wprestrequest');
        }

        $tmp = wp_tempnam('fs-agent-customer-upload');
        file_put_contents($tmp, 'fixture');
        $tempFiles[] = $tmp;

        $_FILES = ['file' => [
            'name'     => 'fixture.txt',
            'type'     => 'text/plain',
            'tmp_name' => $tmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => 7,
        ]];

        // Outside a REST request validate() hands its exception to the handle_exception action. Rethrow it first.
        $hook = $app->config->get('app.hook_prefix') . 'handle_exception';
        $rethrow = function ($e) {
            throw $e;
        };
        add_action($hook, $rethrow, 1);

        $switchTo($userId);
        try {
            $request = new \FluentSupport\Framework\Http\Request\Request($app, [], $params);
            $response = (new UploaderController())->{$method}($request);
        } catch (ValidationException $e) {
            $errors = (array) $e->errors();
            return isset($errors['message']) ? (string) $errors['message'] : 'passed';
        } finally {
            $switchTo($adminId);
            remove_action($hook, $rethrow, 1);
            $_FILES = [];
        }

        $data = $response instanceof \WP_REST_Response ? $response->get_data() : $response;
        return is_array($data) && isset($data['message']) ? (string) $data['message'] : wp_json_encode($data);
    };

    try {
        FsTest::case('portal upload as agent and customer: own ticket by its public number', function () use ($upload, $ownSerial, $ownTicket) {
            FsTest::assert($ownSerial !== (int) $ownTicket->id, 'fixture serial differs from the row id');

            FsTest::assertSame('passed', $upload('uploadPortalTicketFiles', ['ticket_id' => $ownSerial]), 'upload to their own customer ticket');
        });

        FsTest::case('portal upload as agent and customer: another customer\'s ticket is refused', function () use ($upload, $otherSerial) {
            $result = $upload('uploadPortalTicketFiles', ['ticket_id' => $otherSerial]);

            FsTest::assertSame(PortalService::notFound()->getMessage(), $result, 'refused like an unknown ticket');
        });

        FsTest::case('portal upload as agent and customer: own ticket opened from the email\'s signed link', function () use ($upload, $ownTicket, $ownSerial) {
            if (!\FluentSupport\App\Services\Helper::isPublicSignedTicketEnabled()) {
                FsTest::skip('signed ticket links are turned off on this site');
                return;
            }
            $hash = Ticket::find($ownTicket->id)->hash;
            FsTest::assert((bool) $hash, 'the fixture ticket has a hash');

            FsTest::assertSame('passed', $upload('uploadPortalTicketFiles', ['ticket_id' => $ownSerial, 'intended_ticket_hash' => $hash]), 'upload from the signed view');

            $result = $upload('uploadPortalTicketFiles', ['ticket_id' => $ownSerial, 'intended_ticket_hash' => 'wrong' . $hash]);
            FsTest::assert($result !== 'passed', 'a wrong hash is refused, got: ' . $result);
        });

        FsTest::case('portal upload as agent and customer: the quota counts the customer\'s pending files', function () use ($upload, $customer, $ownTicket, $ownSerial, $maxFileUpload, &$tempFiles) {
            if ($maxFileUpload <= 0) {
                FsTest::skip('max_file_upload is unlimited on this site');
                return;
            }

            for ($i = 0; $i < $maxFileUpload; $i++) {
                $path = wp_tempnam('fs-agent-customer-upload');
                file_put_contents($path, 'fixture');
                $tempFiles[] = $path;
                Attachment::create([
                    'ticket_id' => $ownTicket->id,
                    'person_id' => $customer->id,
                    'file_type' => 'text/plain',
                    'file_path' => $path,
                    'full_url'  => 'https://example.invalid/fixture.txt',
                    'title'     => 'fixture.txt',
                    'driver'    => 'local',
                    'status'    => 'in-active',
                    'settings'  => ['local_temp_path' => $path],
                ]);
            }

            $result = $upload('uploadPortalTicketFiles', ['ticket_id' => $ownSerial]);

            FsTest::assert(strpos($result, 'maximum of') !== false, 'the uploader is the customer record, got: ' . $result);
        });

        FsTest::case('portal upload as agent and customer: a file uploaded on the create form is attached to the new ticket', function () use ($customer, $switchTo, $userId, $adminId, $marker, &$tempFiles) {
            // The row the portal upload leaves behind: pending, no ticket yet, owned by the customer record.
            $path = wp_tempnam('fs-agent-customer-upload');
            file_put_contents($path, 'fixture');
            $tempFiles[] = $path;
            $pending = Attachment::create([
                'person_id' => $customer->id,
                'file_type' => 'text/plain',
                'file_path' => $path,
                'full_url'  => 'https://example.invalid/fixture.txt',
                'title'     => 'fixture.txt',
                'driver'    => 'local',
                'status'    => 'in-active',
                'settings'  => ['local_temp_path' => $path],
            ]);
            $hash = $pending->file_hash;

            $switchTo($userId);
            try {
                $result = FsTest::rest('POST', '/customer-portal/tickets', [
                    'title'       => 'Agent as customer create ' . $marker,
                    'content'     => '<p>With a file</p>',
                    'attachments' => [$hash],
                ]);
            } finally {
                $switchTo($adminId);
            }

            $ticket = Ticket::where('customer_id', $customer->id)->where('title', 'Agent as customer create ' . $marker)->first();
            FsTest::assert((bool) $ticket, 'the ticket is created, got: ' . wp_json_encode($result));
            FsFactory::adoptRestTicket($ticket);

            $attachment = Attachment::where('file_hash', $hash)->first();
            FsTest::assertSame((int) $ticket->id, (int) $attachment->ticket_id, 'the file is attached to the new ticket');
            FsTest::assertSame('active', $attachment->status, 'and is active');
        });

        FsTest::case('admin upload route: the agent is still held to agent ticket access', function () use ($upload, $ownTicket) {
            $result = $upload('uploadTicketFiles', ['ticket_id' => $ownTicket->id]);

            FsTest::assert(strpos($result, 'You do not have permission to upload a file to this ticket') !== false, 'agent path unchanged, got: ' . $result);
        });
    } finally {
        $switchTo($adminId);

        $attachments = Attachment::whereIn('person_id', [$customer->id, $other->id, $agent->id])->get();
        foreach ($attachments as $attachment) {
            if ($attachment->file_path && file_exists($attachment->file_path)) {
                @unlink($attachment->file_path);
            }
            $attachment->delete();
        }

        foreach ($tempFiles as $path) {
            if (file_exists($path)) {
                @unlink($path);
            }
        }

        if (!function_exists('wp_delete_user')) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
        }
        if ($userId && get_user_by('ID', $userId)) {
            wp_delete_user($userId);
        }
    }
};
