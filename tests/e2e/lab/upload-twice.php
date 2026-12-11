<?php
// Two FileSystem::put() calls in one real upload request, so the second sees the wp_handle_upload
// closures the first left behind. Served by Apache: only a one-time token from the spec opens it.
require dirname(__DIR__, 6) . '/wp-load.php';

use FluentSupport\App\Services\Includes\FileSystem;

$token = get_option('fs_e2e_upload_twice_token');
delete_option('fs_e2e_upload_twice_token');
if (!$token || !hash_equals($token, (string) ($_POST['token'] ?? ''))) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
    status_header(403);
    exit;
}

$stored = [];
foreach (['first', 'second'] as $part) {
    $file = new class($_FILES[$part]) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        private $file;

        public function __construct($file)
        {
            $this->file = $file;
        }

        public function toArray()
        {
            return $this->file;
        }
    };

    $info = FileSystem::setSubDir('temp_files')->put([$file])[0];
    $stored[] = empty($info['error']) ? FileSystem::getDir() . '/temp_files/' . basename($info['file']) : $info['error'];
}

wp_send_json($stored);
