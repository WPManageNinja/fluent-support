// Opening a deleted ticket by its URL shows a message in both apps, not an endless
// placeholder or an error notice.
import { test, expect } from '@playwright/test';
import { api, openTicket } from '../lib/app.js';
import { php, reseed } from '../lib/lab.js';

const deleteTicket = id => php(`$t = \\FluentSupport\\App\\Models\\Ticket::find(${Number(id)}); $n = (int) $t->serial_number; (new \\FluentSupport\\App\\Services\\Tickets\\TicketService())->deleteTicket($t); echo wp_json_encode(['number' => $n]);`).number;

test.describe('deleted ticket', () => {
    let number;
    let id;
    let portal;

    test.beforeAll(() => {
        id = reseed().ticket_view;
        // The portal turns agents away, so it is opened as a subscriber.
        portal = php(`$p = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'E2E portal', 'post_content' => '[fluent_support_portal]']); $name = 'e2e-portal-' . time(); $u = wp_insert_user(['user_login' => $name, 'user_email' => $name . '@example.test', 'user_pass' => wp_generate_password(20), 'role' => 'subscriber']); $c = \\FluentSupport\\App\\Models\\Customer::create(['user_id' => $u, 'email' => $name . '@example.test', 'first_name' => 'Portal', 'status' => 'active']); $t = \\FluentSupport\\App\\Models\\Ticket::create(['customer_id' => $c->id, 'mailbox_id' => \\FluentSupport\\App\\Services\\Helper::getDefaultMailBox()->id, 'title' => 'E2E portal ticket', 'content' => '<p>Opening</p>', 'status' => 'active', 'privacy' => 'private']); $e = time() + 3600; echo wp_json_encode(['id' => $p, 'url' => get_permalink($p), 'user' => $u, 'ticket' => $t->id, 'number' => (int) \\FluentSupport\\App\\Models\\Ticket::find($t->id)->serial_number, 'domain' => parse_url(home_url(), PHP_URL_HOST), 'name' => LOGGED_IN_COOKIE, 'value' => wp_generate_auth_cookie($u, $e, 'logged_in')]);`);
    });

    test.afterAll(() => {
        php(`require_once ABSPATH . 'wp-admin/includes/user.php'; \\FluentSupport\\App\\Models\\Customer::where('user_id', ${Number(portal.user)})->delete(); wp_delete_user(${Number(portal.user)}); wp_delete_post(${Number(portal.id)}, true); echo '[]';`);
    });

    test('a ticket deleted elsewhere, then refreshed, becomes the not-found page', async ({ page }) => {
        await openTicket(page, id);
        number = deleteTicket(id);

        const loaded = api(page, 'GET', `tickets/${id}`);
        await page.reload();
        expect((await loaded).status()).toBe(404);

        await expect(page.locator('.fs_ticket_error_message .fs_error_title')).toHaveText('This ticket no longer exists.');
        await expect(page.locator('.fs_ticket_error_message .fs_error_icon')).toBeVisible();
        await expect(page.locator('.fs_ticket_view_skeleton')).toHaveCount(0);
        await expect(page.locator('.el-notification')).toHaveCount(0);

        await page.locator('.fs_error_link').click();
        await expect(page).toHaveURL(/#\/tickets$/);
    });

    const asCustomer = async context => {
        await context.clearCookies();
        await context.addCookies([{ name: portal.name, value: portal.value, domain: portal.domain, path: '/' }]);
    };

    test('a portal reply to a ticket deleted meanwhile shows the message and keeps the text', async ({ page, context }) => {
        await asCustomer(context);
        await page.goto(`${portal.url}#/ticket/${portal.number}/view`);
        await page.locator('.fs_ticket_reply_text').click();
        const editor = page.frameLocator('.fs_ticket_reply_box iframe').locator('body');
        await editor.click();
        await page.keyboard.type('Late reply');
        deleteTicket(portal.ticket);

        const sent = api(page, 'POST', `customer-portal/tickets/${portal.number}/responses`);
        await page.locator('.fs_ticket_reply_box .fs_reply_btn').click();
        expect((await sent).status()).toBe(404);

        await expect(page.locator('.fs_ticket_reply_box .el-form-item__error')).toHaveText('This ticket no longer exists or you do not have access to it.');
        await expect(editor).toContainText('Late reply');

        // Refreshing keeps it too, until there is nothing left to lose.
        const refresh = async () => {
            const loaded = api(page, 'GET', `customer-portal/tickets/${portal.number}`);
            await page.locator('.fs_ticket_refresh_btn').click();
            expect((await loaded).status()).toBe(404);
        };
        await refresh();
        await expect(page.locator('.el-notification')).toContainText('no longer exists');
        await expect(editor).toContainText('Late reply');

        await editor.click();
        await page.keyboard.press('ControlOrMeta+A');
        await page.keyboard.press('Backspace');
        await expect(editor).not.toContainText('Late reply');
        await page.locator('.fs_ticket_subject').click();
        await refresh();
        await expect(page.locator('.fs_ticket_reply_box')).toHaveCount(0);
    });

    test('the customer portal says the ticket no longer exists', async ({ page, context }) => {
        await asCustomer(context);
        const loaded = api(page, 'GET', `customer-portal/tickets/${number}`);
        await page.goto(`${portal.url}#/ticket/${number}/view`);
        expect((await loaded).status()).toBe(404);

        await expect(page.locator('.fs_ticket')).toContainText('This ticket no longer exists or you do not have access to it.');
        await expect(page.locator('.fs_portal_skeleton')).toHaveCount(0);
        await expect(page.locator('.el-notification')).toHaveCount(0);
        await page.getByRole('button', { name: 'View Your Tickets' }).click();
        await expect(page.getByText('no longer exists')).toHaveCount(0);
    });
});
