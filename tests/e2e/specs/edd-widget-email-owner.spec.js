// The EDD purchases card in the ticket sidebar never shows an account that set
// the customer's email without proving it; a verified account still shows.
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { test, expect } from '@playwright/test';
import { api, openTicket, watchErrors } from '../lib/app.js';

const EDD = 'easy-digital-downloads/easy-digital-downloads.php';
const repo = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');

// EDD and WooCommerce together pass WP-CLI's default memory limit.
function php(code) {
    const out = execFileSync('bash', [path.join(repo, 'tests/bin/lab'), 'wp', '--exec=ini_set("memory_limit", "512M");', 'eval', code], {
        cwd: repo,
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'pipe'],
    });
    const start = out.search(/[[{]/);
    if (start === -1) {
        throw new Error('No JSON from the lab:\n' + out.slice(0, 500));
    }
    return JSON.parse(out.slice(start));
}

const seed = marker => `
$download = wp_insert_post(['post_type' => 'download', 'post_status' => 'publish', 'post_title' => '${marker} download']);
$mailbox = \\FluentSupport\\App\\Services\\Helper::getDefaultMailBox()->id;
$make = function ($slug, $unverified, $price) use ($download, $mailbox) {
    $email = '${marker}-' . $slug . '@example.invalid';
    $user = wp_insert_user(['user_login' => '${marker}-' . $slug, 'user_email' => $email, 'user_pass' => wp_generate_password(20), 'role' => 'subscriber']);
    if ($unverified) { update_user_meta($user, \\FluentSupport\\App\\Services\\EmailClaimService::UNVERIFIED_META_KEY, $email); }
    $payment = edd_insert_payment(['price' => $price, 'user_email' => $email, 'purchase_key' => md5(uniqid('', true)), 'currency' => 'USD', 'gateway' => 'manual', 'status' => 'complete',
        'downloads' => [['id' => $download, 'quantity' => 1]],
        'cart_details' => [['name' => '${marker} download', 'id' => $download, 'item_number' => ['id' => $download, 'options' => []], 'price' => $price, 'item_price' => $price, 'quantity' => 1, 'subtotal' => $price, 'tax' => 0, 'discount' => 0]],
        'user_info' => ['id' => $user, 'email' => $email, 'first_name' => 'E2E', 'last_name' => $slug]]);
    // A guest record on the email: not linked to any account, as piping and guest forms leave it.
    $customer = \\FluentSupport\\App\\Models\\Customer::create(['email' => $email, 'first_name' => 'E2E', 'last_name' => $slug, 'status' => 'active']);
    $ticket = \\FluentSupport\\App\\Models\\Ticket::create(['customer_id' => $customer->id, 'mailbox_id' => $mailbox, 'title' => '${marker} ' . $slug, 'content' => '<p>Where is my order?</p>', 'status' => 'active']);
    return ['user' => $user, 'payment' => $payment, 'customer' => $customer->id, 'ticket' => $ticket->id,
        'linked' => (int) \\FluentSupport\\App\\Models\\Customer::find($customer->id)->user_id,
        'unverified' => \\FluentSupport\\App\\Services\\EmailClaimService::isUnverified($user)];
};
echo wp_json_encode(['download' => $download, 'victim' => $make('victim', true, 77), 'owner' => $make('owner', false, 55)]);
`;

const teardown = data => `
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach (json_decode('${JSON.stringify([data.victim, data.owner])}', true) as $row) {
    \\FluentSupport\\App\\Models\\Ticket::where('id', $row['ticket'])->delete();
    \\FluentSupport\\App\\Models\\Customer::where('id', $row['customer'])->delete();
    if ($row['payment']) { edd_delete_purchase($row['payment']); }
    wp_delete_user($row['user']);
}
wp_delete_post(${Number(data.download)}, true);
echo '[]';
`;

test.describe('EDD purchases widget and unproven emails', () => {
    let data;
    let wasActive;

    // Activated in its own request, so EDD is fully loaded when the data is seeded.
    test.beforeAll(() => {
        wasActive = php(`echo wp_json_encode(['active' => is_plugin_active('${EDD}')]);`).active;
        if (!wasActive) {
            const activated = php(`$r = activate_plugin('${EDD}'); echo wp_json_encode(['error' => is_wp_error($r) ? $r->get_error_message() : null]);`);
            // Fail, never skip: a skipped run would not prove the widget hides anything.
            if (activated.error) {
                throw new Error(`Easy Digital Downloads could not be activated (${activated.error}). Re-run: bash tests/bin/lab setup`);
            }
        }
        data = php(seed('fse2e-edd-' + Date.now().toString(36)));
    });

    test.afterAll(() => {
        try {
            if (data) {
                php(teardown(data));
            }
        } finally {
            // Left active, EDD and WooCommerce exhaust the other specs' WP-CLI memory.
            if (wasActive === false) {
                php(`deactivate_plugins('${EDD}'); echo '[]';`);
            }
        }
    });

    // Opens the ticket and returns the sidebar's extra widgets as the API sent them.
    const openWithWidgets = async (page, ticketId) => {
        const widgets = page.waitForResponse(response => response.url().includes(`fluent-support/v2/tickets/${ticketId}/widgets`)
            && decodeURIComponent(response.url()).includes('extra_widgets'));
        await openTicket(page, ticketId);
        const response = await widgets;
        expect(response.status()).toBe(200);
        await expect(page.locator('.fs_widget_skeleton')).toHaveCount(0);
        return (await response.json()).extra_widgets || {};
    };

    test('a ticket from the real customer never shows the purchases of an account that did not prove the email', async ({ page }) => {
        expect(data.victim.linked, 'precondition: the customer record is not linked to an account').toBe(0);
        expect(data.victim.unverified, 'precondition: the other account never proved the email').toBe(true);
        const assertNoErrors = watchErrors(page);

        const widgets = await openWithWidgets(page, data.victim.ticket);

        expect(widgets).not.toHaveProperty('edd_purchases');
        await expect(page.locator('.fs_tk_widget_edd_purchases')).toHaveCount(0);
        await expect(page.locator('.fs_view_ticket')).not.toContainText('EDD Purchases');
        assertNoErrors();
    });

    test('a verified account on the same kind of record still shows its purchases', async ({ page }) => {
        expect(data.owner.linked, 'precondition: the customer record is not linked to an account').toBe(0);
        expect(data.owner.unverified).toBe(false);
        const assertNoErrors = watchErrors(page);

        const widgets = await openWithWidgets(page, data.owner.ticket);

        expect(widgets).toHaveProperty('edd_purchases');
        const card = page.locator('.fs_tk_widget_edd_purchases');
        await expect(card).toBeVisible();
        await expect(card).toContainText('EDD Purchases');
        assertNoErrors();
    });
});
