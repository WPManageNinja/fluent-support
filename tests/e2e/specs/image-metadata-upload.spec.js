// Images uploaded over real HTTP lose their metadata. The lab suite cannot reach this path:
// wp_handle_upload() refuses a file PHP did not receive as an upload.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { test, expect } from '@playwright/test';
import { adminPage, fixtures } from '../lib/app.js';
import { php } from '../lib/lab.js';

const dir = path.dirname(fileURLToPath(import.meta.url));
const jpeg = fs.readFileSync(path.join(dir, '../../integration/fixtures/images/exif-gps.jpg'));
const stored = [];

// A GIF with an XMP packet holding a GPS position and a comment block.
function taggedGif() {
    return Buffer.from(php(`$i = imagecreatetruecolor(4, 2); ob_start(); imagegif($i); $g = 'GIF89a' . substr(ob_get_clean(), 6);
        $p = ord($g[10]); $h = 13 + (($p & 0x80) ? 3 * (2 << ($p & 7)) : 0);
        $xmp = "!\\xFF\\x0BXMP DataXMP<x:xmpmeta><exif:GPSLatitude>51,30N</exif:GPSLatitude></x:xmpmeta>\\x01" . implode('', array_map('chr', range(0xFF, 0))) . "\\x00";
        echo wp_json_encode([base64_encode(substr($g, 0, $h) . $xmp . "!\\xFE\\x04home\\x00" . substr($g, $h))]);`)[0], 'base64');
}

// What metadata the stored file still holds.
function leftovers(file) {
    stored.push(file);
    return php(`$f = base64_decode('${Buffer.from(file).toString('base64')}'); $d = (string) @file_get_contents($f); $e = @exif_read_data($f) ?: [];
        echo wp_json_encode(['exists' => $d !== '', 'gps' => !empty($e['GPSLatitude']) || strpos($d, 'GPSLatitude') !== false, 'camera' => strpos($d, 'NIKON') !== false, 'comment' => strpos($d, 'home') !== false]);`);
}

const clean = { exists: true, gps: false, camera: false, comment: false };

test.describe('Image metadata on real uploads', () => {
    test.afterAll(() => {
        php(`foreach (json_decode(base64_decode('${Buffer.from(JSON.stringify(stored)).toString('base64')}'), true) as $f) { @unlink($f); } echo '[]';`);
    });

    test('an agent upload of a JPEG and a GIF stores them without metadata', async ({ page }) => {
        await page.goto(adminPage);
        const rest = await page.evaluate(() => window.fluentSupportAdmin.rest);

        for (const [name, mimeType, buffer] of [['photo.jpg', 'image/jpeg', jpeg], ['photo.gif', 'image/gif', taggedGif()]]) {
            const response = await page.request.post(`${rest.url}/ticket_file_upload`, {
                headers: { 'X-WP-Nonce': rest.nonce },
                multipart: { ticket_id: String(fixtures().ticket_view), file: { name, mimeType, buffer } },
            });
            expect(response.status(), name).toBe(200);
            const hash = (await response.json()).attachments[0];

            const file = php(`echo wp_json_encode([\\FluentSupport\\App\\Models\\Attachment::where('file_hash', '${hash}')->value('file_path')]);`)[0];
            expect(leftovers(file), name).toEqual(clean);
        }
    });

    test('two uploads in one request are both stripped', async ({ page }) => {
        const token = php(`$t = wp_generate_password(32, false); update_option('fs_e2e_upload_twice_token', $t, false); echo wp_json_encode([$t]);`)[0];

        const response = await page.request.post('/wp-content/plugins/fluent-support/tests/e2e/lab/upload-twice.php', {
            multipart: {
                token,
                first: { name: 'first.jpg', mimeType: 'image/jpeg', buffer: jpeg },
                second: { name: 'second.jpg', mimeType: 'image/jpeg', buffer: jpeg },
            },
        });
        expect(response.status()).toBe(200);

        const [first, second] = await response.json();
        expect(leftovers(first), 'first put()').toEqual(clean);
        expect(leftovers(second), 'second put()').toEqual(clean);
    });
});
