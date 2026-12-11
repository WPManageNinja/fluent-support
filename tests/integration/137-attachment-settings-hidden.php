<?php
/**
 * Attachment JSON never carries `settings` (it holds local_temp_path, the absolute
 * server path, and remote storage keys). Server code still reads it from the model.
 */

use FluentSupport\App\Models\Attachment;
use FluentSupport\App\Models\Ticket;
use FluentSupport\App\Modules\PermissionManager;

return function () {
    FsTest::case('attachment settings: ticket attachments serialize without the server path', function () {
        $ticket = FsFactory::ticket();
        $path = '/srv/uploads/fluent-support/ticket_' . $ticket->id . '/' . FsTest::uniq('file') . '.png';

        $attachment = Attachment::create([
            'ticket_id'  => $ticket->id,
            'person_id'  => $ticket->customer_id,
            'file_type'  => 'image/png',
            'file_path'  => $path,
            'full_url'   => 'http://example.test/file.png',
            'title'      => 'file.png',
            'driver'     => 'local',
            'status'     => 'active',
            'settings'   => ['local_temp_path' => $path],
        ]);

        try {
            $json = wp_json_encode(Attachment::where('ticket_id', $ticket->id)->get()->toArray());
            FsTest::assert(strpos($json, 'settings') === false, 'settings key absent, got: ' . $json);
            FsTest::assert(strpos($json, $path) === false, 'server path absent, got: ' . $json);

            $fresh = Attachment::find($attachment->id);
            FsTest::assertSame($path, $fresh->settings['local_temp_path'], 'server code still reads settings');
        } finally {
            Attachment::where('id', $attachment->id)->delete();
        }
    });

    FsTest::case('attachment settings: the portal and agent ticket routes do not send the server path', function () {
        $adminId = get_current_user_id();
        $marker  = FsFactory::marker() . '-attset';
        $userId  = wp_insert_user([
            'user_login' => substr($marker, 0, 60),
            'user_email' => $marker . '@example.invalid',
            'user_pass'  => wp_generate_password(20),
            'role'       => 'subscriber',
        ]);
        $customer   = FsFactory::customer(['email' => $marker . '@example.invalid', 'user_id' => $userId]);
        $ticket     = FsFactory::ticket(['customer_id' => $customer->id, 'privacy' => 'private', 'status' => 'active']);
        $path       = '/srv/uploads/fluent-support/ticket_' . $ticket->id . '/' . $marker . '.png';
        $attachment = Attachment::create([
            'ticket_id' => $ticket->id,
            'person_id' => $customer->id,
            'file_type' => 'image/png',
            'file_path' => $path,
            'full_url'  => 'http://example.test/file.png',
            'title'     => 'file.png',
            'driver'    => 'local',
            'status'    => 'active',
            'settings'  => ['local_temp_path' => $path],
        ]);
        $serial = (int) Ticket::find($ticket->id)->serial_number;

        try {
            wp_set_current_user($userId);
            PermissionManager::currentUserPermissions(false);
            $portal = FsTest::rest('GET', 'customer-portal/tickets/' . $serial);
            $portalJson = wp_json_encode($portal['data']);
            FsTest::assertSame(200, (int) $portal['status'], 'portal ticket status');
            FsTest::assert(strpos($portalJson, $marker . '.png') === false && strpos($portalJson, 'local_temp_path') === false, 'portal response leaks the path: ' . $portalJson);
            FsTest::assert(strpos($portalJson, 'file.png') !== false, 'attachment itself is still sent');

            wp_set_current_user($adminId);
            PermissionManager::currentUserPermissions(false);
            $agent = FsTest::rest('GET', 'tickets/' . $ticket->id, ['with' => ['attachments']]);
            $agentJson = wp_json_encode($agent['data']);
            FsTest::assert(strpos($agentJson, 'local_temp_path') === false, 'agent response leaks the path: ' . $agentJson);
        } finally {
            wp_set_current_user($adminId);
            PermissionManager::currentUserPermissions(false);
            Attachment::where('id', $attachment->id)->delete();
        }
    });
};
