<?php
/**
 * Controller errors carry a fitting HTTP status: a missing record is 404, an
 * exception thrown with a 401/403/404/409 code keeps it, everything else is
 * 422. A missing record's message never names the model class.
 */

return function () {

    FsTest::case('a missing ticket is 404 with a message', function () {
        $result = FsTest::rest('GET', '/tickets/999999999');

        FsTest::assertSame(404, $result['status'], 'status');
        FsTest::assertSame('This ticket no longer exists.', $result['data']['message'] ?? null, 'message');
    });

    FsTest::case('an invalid bulk value is still 422', function () {
        $ticket = FsFactory::ticket();
        $result = FsTest::rest('POST', '/tickets/bulk-actions', [
            'bulk_action' => 'change_priority',
            'ticket_ids'  => [$ticket->id],
            'priority'    => 'not-a-priority',
        ]);

        FsTest::assertSame(422, $result['status'], 'status');
        FsTest::assertSame('Invalid ticket priority.', $result['data']['message'] ?? null, 'message unchanged');
    });
};
