// Deleting a reply or an activity line needs "Delete Tickets & Individual Responses".
// An agent who can only manage tickets gets no Delete in the thread and the server
// refuses the request; with the permission the same agent sees Delete and it works.
import { test, expect } from '@playwright/test';
import { api, fixtures, openTicket, watchErrors } from '../lib/app.js';
import { baseURL, conversations, php, reseed, userCookies } from '../lib/lab.js';

const login = 'fs-e2e-limited';
const manage = ['fst_view_dashboard', 'fst_manage_own_tickets', 'fst_manage_unassigned_tickets', 'fst_manage_other_tickets'];

const removeAgent = () => php(`require_once ABSPATH . 'wp-admin/includes/user.php';
    $user = get_user_by('login', '${login}');
    if ($user) {
        \\FluentSupport\\App\\Models\\Agent::where('user_id', $user->ID)->delete();
        wp_delete_user($user->ID);
    }
    echo '{}';`);

test.describe('deleting from the ticket thread', () => {
    let fx;
    let agent;
    let context;
    let page;
    let checkErrors;

    const permit = permissions => php(`\\FluentSupport\\App\\Modules\\PermissionManager::attachPermissions(${agent.user}, json_decode('${JSON.stringify(permissions)}', true)); echo '{}';`);
    const thread = () => page.locator('.fs_threads_container article.fs_conversation_message');
    const reply = () => thread().filter({ hasText: `Agent answer ${fx.marker}` });
    const activity = () => thread().filter({ hasText: `closed the ticket ${fx.marker}` });
    const menuItem = name => page.locator('.el-dropdown-menu__item:visible', { hasText: name });

    test.beforeAll(() => {
        reseed();
        fx = fixtures();
        removeAgent();
        // An agent who is no administrator (WooCommerce keeps subscribers out of wp-admin),
        // and an activity line on the view ticket.
        agent = php(`global $wpdb;
            $at = gmdate('Y-m-d H:i:s');
            $user = wp_insert_user(['user_login' => '${login}', 'user_email' => '${login}@example.test', 'user_pass' => wp_generate_password(32), 'role' => 'author']);
            $wpdb->insert($wpdb->prefix . 'fs_persons', ['person_type' => 'agent', 'user_id' => $user, 'email' => '${login}@example.test', 'first_name' => 'Lena', 'last_name' => 'Limited', 'status' => 'active', 'hash' => md5('${login}'), 'created_at' => $at, 'updated_at' => $at]);
            $wpdb->insert($wpdb->prefix . 'fs_conversations', ['ticket_id' => ${fx.ticket_view}, 'person_id' => ${fx.admin_agent}, 'conversation_type' => 'internal_info', 'content' => 'closed the ticket ${fx.marker}', 'source' => 'web', 'content_hash' => md5('activity ${fx.marker}'), 'created_at' => $at, 'updated_at' => $at]);
            echo wp_json_encode(['user' => (int) $user, 'activity' => (int) $wpdb->insert_id]);`);
    });

    test.afterAll(() => removeAgent());

    test.beforeEach(async ({ browser }) => {
        context = await browser.newContext({ baseURL, viewport: { width: 1440, height: 900 }, storageState: { cookies: userCookies(agent.user), origins: [] } });
        page = await context.newPage();
        checkErrors = watchErrors(page);
    });

    test.afterEach(async () => {
        await context.close();
        checkErrors();
    });

    test('an agent who can only manage tickets gets no Delete, and the server refuses one', async () => {
        permit(manage);
        await openTicket(page, fx.ticket_view);

        await reply().locator('.fs_more_btn').click();
        await expect(menuItem('Edit')).toBeVisible();
        await expect(menuItem('Delete')).toHaveCount(0);
        await page.keyboard.press('Escape');

        // Delete is the activity line's only action, so it has no menu at all.
        await expect(activity()).toHaveCount(1);
        await expect(activity().locator('.fs_more_btn')).toHaveCount(0);

        // The same request the Delete item sends, as this agent.
        const status = await page.evaluate(async route => {
            const { url, nonce } = window.fluentSupportAdmin.rest;
            const response = await fetch(`${url}/${route}`, { method: 'POST', headers: { 'X-WP-Nonce': nonce, 'X-HTTP-Method-Override': 'DELETE' } });
            return response.status;
        }, `tickets/${fx.ticket_view}/responses/${fx.reply_agent}`);

        expect(status).toBe(403);
        expect(conversations(fx.ticket_view).some(row => Number(row.id) === fx.reply_agent)).toBe(true);
    });

    test('with the delete permission the same agent sees Delete and it deletes', async () => {
        permit([...manage, 'fst_delete_tickets']);
        await openTicket(page, fx.ticket_view);

        await reply().locator('.fs_more_btn').click();
        await expect(menuItem('Delete')).toBeVisible();
        await page.keyboard.press('Escape');

        await activity().hover();
        await activity().locator('.fs_more_btn').click();
        await menuItem('Delete').click();
        const deleted = api(page, 'DELETE', `tickets/${fx.ticket_view}/responses/${agent.activity}`);
        await page.getByRole('button', { name: 'Delete Response' }).click();
        expect((await deleted).status()).toBe(200);

        await expect(activity()).toHaveCount(0);
        expect(conversations(fx.ticket_view, ['internal_info'])).toEqual([]);
    });
});
