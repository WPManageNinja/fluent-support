// An agent with "Manage Overall Settings" who is restricted from a mailbox does not
// see it on the Business Inboxes screen, cannot open its settings, and the server
// refuses to move its tickets out or delete it.
import { test, expect } from '@playwright/test';
import { adminPage, api, fixtures, watchErrors } from '../lib/app.js';
import { baseURL, php, reseed, ticket, userCookies } from '../lib/lab.js';

const login = 'fs-e2e-mailbox-restricted';

const removeAgent = () => php(`require_once ABSPATH . 'wp-admin/includes/user.php';
    $user = get_user_by('login', '${login}');
    if ($user) {
        $personIds = \\FluentSupport\\App\\Models\\Agent::where('user_id', $user->ID)->pluck('id')->all();
        \\FluentSupport\\App\\Models\\Meta::where('object_type', 'person_meta')->whereIn('object_id', $personIds ?: [0])->delete();
        \\FluentSupport\\App\\Models\\Agent::where('user_id', $user->ID)->delete();
        wp_delete_user($user->ID);
    }
    echo '{}';`);

test.describe('a mailbox the agent is restricted from', () => {
    let fx;
    let agent;
    let context;
    let page;
    let checkErrors;

    const card = name => page.locator('.fs_mailbox_card', { hasText: name });
    const request = (method, route, body) => page.evaluate(async ([method, route, body]) => {
        const { url, nonce } = window.fluentSupportAdmin.rest;
        const response = method === 'GET'
            ? await fetch(`${url}/${route}`, { headers: { 'X-WP-Nonce': nonce } })
            : await fetch(`${url}/${route}`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonce, 'X-HTTP-Method-Override': method, 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
            });
        return response.status;
    }, [method, route, body]);

    test.beforeAll(() => {
        reseed();
        fx = fixtures();
        removeAgent();
        // A settings manager (no administrator) restricted from the second mailbox.
        agent = php(`global $wpdb;
            $at = gmdate('Y-m-d H:i:s');
            $user = wp_insert_user(['user_login' => '${login}', 'user_email' => '${login}@example.test', 'user_pass' => wp_generate_password(32), 'role' => 'author']);
            $wpdb->insert($wpdb->prefix . 'fs_persons', ['person_type' => 'agent', 'user_id' => $user, 'email' => '${login}@example.test', 'first_name' => 'Rita', 'last_name' => 'Restricted', 'status' => 'active', 'hash' => md5('${login}'), 'created_at' => $at, 'updated_at' => $at]);
            $agent = \\FluentSupport\\App\\Models\\Agent::find($wpdb->insert_id);
            $agent->updateMeta('agent_restrictions', ['businessBoxRestrictions' => 'yes', 'restrictedBusinessBoxes' => [${fx.mailbox2}]]);
            \\FluentSupport\\App\\Modules\\PermissionManager::attachPermissions($user, ['fst_view_dashboard', 'fst_manage_settings', 'fst_manage_other_tickets']);
            echo wp_json_encode(['user' => (int) $user]);`);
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

    test('the Business Inboxes screen leaves it out', async () => {
        const loaded = api(page, 'GET', 'mailboxes');
        await page.goto(adminPage + '#/mailboxes');
        await loaded;

        await expect(card(`E2E Box ${fx.marker}`)).toHaveCount(1);
        await expect(card(`E2E Second Box ${fx.marker}`)).toHaveCount(0);
    });

    test('its settings page does not open: the agent is sent back to the list', async () => {
        const refused = api(page, 'GET', `mailboxes/${fx.mailbox2}`);
        await page.goto(adminPage + `#/mailboxes/${fx.mailbox2}/settings`);
        expect((await refused).status()).toBe(422);

        await expect(page.locator('.el-notification', { hasText: 'You do not have access to the specified mailbox' })).toBeVisible();
        await expect(page).toHaveURL(/#\/mailboxes$/);
        await expect(card(`E2E Box ${fx.marker}`)).toHaveCount(1);
        await expect(page.getByText(`E2E Second Box ${fx.marker}`)).toHaveCount(0);
    });

    test('its tickets cannot be moved out and it cannot be deleted', async () => {
        await page.goto(adminPage + '#/mailboxes');

        expect(await request('PUT', `mailboxes/${fx.mailbox2}/move_tickets`, { new_box_id: fx.mailbox, move_type: 'All' })).toBe(422);
        expect(await request('DELETE', `mailboxes/${fx.mailbox2}`, { fallback_id: fx.mailbox })).toBe(422);

        expect(Number(ticket(fx.ticket_other_box).mailbox_id)).toBe(fx.mailbox2);
        expect(await request('GET', `tickets/${fx.ticket_other_box}`)).toBe(403);
    });
});
