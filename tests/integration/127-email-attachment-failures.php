<?php
/**
 * Email attachment failures remain observable after the email itself is accepted.
 *
 * The remote download is faked and wp_upload_bits() is made to return the same
 * error shape WordPress uses when fopen() cannot create the attachment file.
 */

use FluentSupport\App\Services\Includes\UploadService;

return function () {
    FsTest::case('email attachment download failures emit a categorized failure event', function () {
        $events = [];
        $failDownload = function () {
            return new \WP_Error('http_request_failed', 'Simulated download failure');
        };
        $captureFailure = function ($error, $context) use (&$events) {
            $events[] = compact('error', 'context');
        };

        add_filter('pre_http_request', $failDownload, 10, 3);
        add_action('fluent_support/email_attachment_failed', $captureFailure, 10, 2);

        try {
            $upload = UploadService::handleEmailAttachments([
                'url'         => 'https://pipe.invalid/attachment.pdf',
                'filename'    => 'attachment.pdf',
                'contentType' => 'application/pdf',
            ], 182045, []);
        } finally {
            remove_action('fluent_support/email_attachment_failed', $captureFailure, 10);
            remove_filter('pre_http_request', $failDownload, 10);
        }

        FsTest::assertSame(null, $upload, 'the existing upload result contract is preserved');
        FsTest::assertSame(1, count($events), 'one failure event emitted');
        if (!$events) {
            return;
        }

        FsTest::assertSame('email_attachment_download_failed', $events[0]['error']->get_error_code(), 'failure is categorized');
        FsTest::assertSame('download', $events[0]['context']['stage'], 'download stage included');
    });

    FsTest::case('email attachment MIME rejections emit a validation event', function () {
        $events = [];
        $fakeDownload = function () {
            return [
                'headers'  => ['content-type' => 'application/pdf'],
                'body'     => '%PDF-simulated',
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies'  => [],
                'filename' => null,
            ];
        };
        $captureFailure = function ($error, $context) use (&$events) {
            $events[] = compact('error', 'context');
        };

        add_filter('pre_http_request', $fakeDownload, 10, 3);
        add_action('fluent_support/email_attachment_failed', $captureFailure, 10, 2);

        try {
            $upload = UploadService::handleEmailAttachments([
                'url'         => 'https://pipe.invalid/attachment.pdf',
                'filename'    => 'attachment.pdf',
                'contentType' => 'application/pdf',
            ], 182045, ['image/png']);
        } finally {
            remove_action('fluent_support/email_attachment_failed', $captureFailure, 10);
            remove_filter('pre_http_request', $fakeDownload, 10);
        }

        FsTest::assertSame(null, $upload, 'the existing upload result contract is preserved');
        FsTest::assertSame(1, count($events), 'one validation event emitted');
        if (!$events) {
            return;
        }

        FsTest::assertSame('email_attachment_mime_rejected', $events[0]['error']->get_error_code(), 'failure is categorized');
        FsTest::assertSame('validation', $events[0]['context']['stage'], 'validation stage included');
    });

    FsTest::case('email attachment write failures emit a categorized failure event', function () {
        $sandbox = trailingslashit(get_temp_dir()) . sanitize_key(FsTest::uniq('fs-email-attachment'));
        FsTest::assert(wp_mkdir_p($sandbox), 'temporary upload sandbox created');

        $events = [];
        $fakeDownload = function () {
            return [
                'headers'  => ['content-type' => 'application/pdf'],
                'body'     => '%PDF-simulated',
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies'  => [],
                'filename' => null,
            ];
        };
        $redirectUploads = function ($upload) use ($sandbox) {
            $upload['basedir'] = $sandbox;
            $upload['baseurl'] = 'https://uploads.invalid';
            $upload['path'] = $sandbox;
            $upload['url'] = 'https://uploads.invalid';
            $upload['subdir'] = '';
            $upload['error'] = false;
            return $upload;
        };
        $blockWrite = function () {
            return 'Simulated write blocked';
        };
        $captureFailure = function ($error, $context) use (&$events) {
            $events[] = compact('error', 'context');
        };

        add_filter('pre_http_request', $fakeDownload, 10, 3);
        add_filter('upload_dir', $redirectUploads, 1);
        add_filter('wp_upload_bits', $blockWrite, 10, 1);
        add_action('fluent_support/email_attachment_failed', $captureFailure, 10, 2);

        try {
            $upload = UploadService::handleEmailAttachments([
                'url'         => 'https://pipe.invalid/attachment.pdf',
                'filename'    => 'attachment.pdf',
                'contentType' => 'application/pdf',
            ], 182045, []);
        } finally {
            remove_action('fluent_support/email_attachment_failed', $captureFailure, 10);
            remove_filter('wp_upload_bits', $blockWrite, 10);
            remove_filter('upload_dir', $redirectUploads, 1);
            remove_filter('pre_http_request', $fakeDownload, 10);

            $ticketDir = $sandbox . '/fluent-support/ticket_182045';
            $indexFile = $ticketDir . '/index.html';
            if (is_file($indexFile) && !unlink($indexFile)) {
                FsTest::fail('temporary index file could not be removed');
            }
            foreach ([$ticketDir, $sandbox . '/fluent-support', $sandbox] as $directory) {
                if (is_dir($directory) && !rmdir($directory)) {
                    FsTest::fail('temporary directory could not be removed: ' . $directory);
                }
            }
        }

        FsTest::assertSame(null, $upload, 'the existing upload result contract is preserved');
        FsTest::assertSame(1, count($events), 'one failure event emitted');
        if (!$events) {
            return;
        }

        FsTest::assert(is_wp_error($events[0]['error']), 'failure carries a WP_Error');
        FsTest::assertSame('email_attachment_write_failed', $events[0]['error']->get_error_code(), 'failure is categorized');
        FsTest::assertSame(182045, $events[0]['context']['ticket_id'], 'ticket ID included');
        FsTest::assertSame('attachment.pdf', $events[0]['context']['filename'], 'filename sanitized');
        FsTest::assertSame('write', $events[0]['context']['stage'], 'write stage included');
    });

    FsTest::case('a piped attachment is stored under a random name, not the sender\'s', function () {
        $fakeDownload = function () {
            return [
                'headers'  => ['content-type' => 'text/plain'],
                'body'     => 'piped content',
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies'  => [],
                'filename' => null,
            ];
        };

        add_filter('pre_http_request', $fakeDownload, 10, 3);
        try {
            $upload = UploadService::handleEmailAttachments([
                'url'         => 'https://pipe.invalid/invoice.txt',
                'filename'    => 'invoice.txt',
                'contentType' => 'text/plain',
            ], 182046, ['text/plain']);
        } finally {
            remove_filter('pre_http_request', $fakeDownload, 10);
        }

        FsTest::assert(is_array($upload) && !empty($upload['file']), 'the attachment is stored');
        if (!is_array($upload) || empty($upload['file'])) {
            return;
        }

        $storedName = basename($upload['file']);
        wp_delete_file($upload['file']);

        FsTest::assert((bool) preg_match('/^fluent_support-[a-f0-9]{32}___invoice\.txt$/', $storedName), 'stored name carries the random prefix: ' . $storedName);
        FsTest::assertSame($storedName, basename($upload['url']), 'the URL uses the stored name');
        FsTest::assertSame('invoice.txt', $upload['name'], 'the original name is kept for the attachment title');
    });

    FsTest::case('a piped attachment with a long or multibyte name is still stored', function () {
        $fakeDownload = function () {
            return [
                'headers'  => ['content-type' => 'text/plain'],
                'body'     => 'piped content',
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies'  => [],
                'filename' => null,
            ];
        };

        // 206 bytes fits the 255-byte limit alone, but not once the prefix is added.
        $names = [str_repeat('a', 202) . '.txt', str_repeat('রিপোর্ট-', 12) . '.txt', 'a' . str_repeat('é', 120) . '.txt'];
        // The last name is 241 bytes of base, so the 236-byte cut falls inside an "é".

        add_filter('pre_http_request', $fakeDownload, 10, 3);
        try {
            foreach ($names as $name) {
                $upload = UploadService::handleEmailAttachments([
                    'url'         => 'https://pipe.invalid/long.txt',
                    'filename'    => $name,
                    'contentType' => 'text/plain',
                ], 182047, ['text/plain']);

                FsTest::assert(is_array($upload) && !empty($upload['file']), 'stored: ' . mb_substr($name, 0, 12));
                if (!is_array($upload) || empty($upload['file'])) {
                    continue;
                }

                $storedName = basename($upload['file']);
                wp_delete_file($upload['file']);

                FsTest::assert(strlen($storedName) <= 255, 'stored name fits the limit: ' . strlen($storedName));
                FsTest::assert(substr($storedName, -4) === '.txt', 'the extension survives');
                FsTest::assert((bool) preg_match('//u', $storedName), 'the stored name is valid UTF-8, no half character');
                FsTest::assertSame($name, $upload['name'], 'the full name is kept for the attachment title');
            }
        } finally {
            remove_filter('pre_http_request', $fakeDownload, 10);
        }
    });
};
