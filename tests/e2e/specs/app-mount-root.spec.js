// The admin app's root is a compiled Vue component, so HTML on the page is never compiled as a template.
// A Contributor can put their own #alpha_app with {{ }} in a post before the admin-portal shortcode.
import { test, expect } from '@playwright/test';
import { adminPage, watchErrors } from '../lib/app.js';
import { baseURL, php, userCookies } from '../lib/lab.js';

test('a duplicate #alpha_app earlier on the page is never compiled as a template', async ({ page }) => {
    const checkErrors = watchErrors(page);

    // Insert the decoy as soon as <body> exists, before the app element and the bundle.
    await page.addInitScript(() => {
        const insert = () => {
            if (!document.body || window.fsDecoyInserted) {
                return;
            }
            window.fsDecoyInserted = true;
            const decoy = document.createElement('div');
            decoy.id = 'alpha_app';
            decoy.innerHTML = '<b id="fs_decoy">fsdecoy {{ 1336 + 1 }}</b>';
            document.body.insertBefore(decoy, document.body.firstChild);
        };
        new MutationObserver(insert).observe(document, { childList: true, subtree: true });
        insert();
    });

    await page.goto(adminPage + '#/');
    await page.waitForFunction(() => !!window.fluentSupportAppp);

    // The decoy's expression was never evaluated anywhere on the page.
    await expect(page.locator('body')).not.toContainText('fsdecoy 1337');

    // The app still boots and renders its own navbar and dashboard.
    await expect(page.locator('.fs_main_navbar')).toBeVisible();
    await expect(page.locator('.fs_stats_grid .fs_stat_card').first()).toBeVisible();

    checkErrors();
});

test('the navbar renders the server menu items', async ({ page }) => {
    const checkErrors = watchErrors(page);

    await page.goto(adminPage + '#/');

    const nav = page.locator('.fs_main_navbar .fs_nav_container .fs_nav_menu').first();
    await expect(nav.locator('.fs_nav_item[data-key="tickets"]')).toBeVisible();
    await expect(page.locator('.fs_secondary_menu .fs_item_settings .screen-reader-text').first()).toHaveText('Settings');
    await expect(page.locator('.fs_secondary_menu a.fs_item_settings svg').first()).toBeVisible();

    checkErrors();
});

test('the mobile menu opens and the current screen is highlighted', async ({ page }) => {
    const checkErrors = watchErrors(page);

    await page.goto(adminPage + '#/tickets');
    await expect(page.locator('.fs_nav_container .fs_nav_item[data-key="tickets"]')).toHaveClass(/current/);

    await page.setViewportSize({ width: 390, height: 800 });
    await page.locator('[data-fs-menu-toggle]').click();
    await expect(page.locator('[data-fs-offcanvas-menu]')).toHaveClass(/open/);
    await expect(page.locator('.fs_offcanvas_menu_label a', { hasText: 'Tickets' })).toBeVisible();

    checkErrors();
});

test('an agent without settings access sees only the menu items they may open', async ({ browser }) => {
    const login = 'fs-e2e-nav-agent';
    const removeAgent = () => php(`require_once ABSPATH . 'wp-admin/includes/user.php';
        $user = get_user_by('login', '${login}');
        if ($user) {
            \\FluentSupport\\App\\Models\\Agent::where('user_id', $user->ID)->delete();
            wp_delete_user($user->ID);
        }
        echo '{}';`);

    removeAgent();
    const agent = php(`global $wpdb;
        $at = gmdate('Y-m-d H:i:s');
        $user = wp_insert_user(['user_login' => '${login}', 'user_email' => '${login}@example.test', 'user_pass' => wp_generate_password(32), 'role' => 'author']);
        $wpdb->insert($wpdb->prefix . 'fs_persons', ['person_type' => 'agent', 'user_id' => $user, 'email' => '${login}@example.test', 'first_name' => 'Nav', 'last_name' => 'Agent', 'status' => 'active', 'hash' => md5('${login}'), 'created_at' => $at, 'updated_at' => $at]);
        \\FluentSupport\\App\\Modules\\PermissionManager::attachPermissions($user, ['fst_view_dashboard', 'fst_manage_own_tickets']);
        echo wp_json_encode(['user' => (int) $user]);`);

    const context = await browser.newContext({ baseURL, viewport: { width: 1440, height: 900 }, storageState: { cookies: userCookies(agent.user), origins: [] } });
    const page = await context.newPage();
    try {
        await page.goto(adminPage + '#/');
        const nav = page.locator('.fs_nav_container');
        await expect(nav.locator('.fs_nav_item[data-key="tickets"]')).toBeVisible();
        for (const key of ['mailboxes', 'settings', 'customers', 'activity']) {
            await expect(nav.locator(`.fs_nav_item[data-key="${key}"]`)).toHaveCount(0);
        }
    } finally {
        await context.close();
        removeAgent();
    }
});

test.describe('the admin portal shortcode on a frontend page', () => {
    let portal;

    test.beforeAll(() => {
        portal = php(`$id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'FS E2E admin portal',
            'post_content' => '<div id="alpha_app"><b id="fs_decoy">fsdecoy {{ 1336 + 1 }}</b></div>[fluent_support_admin_portal]']);
            echo wp_json_encode(['id' => $id]);`);
    });

    test.afterAll(() => php(`wp_delete_post(${portal.id}, true); echo '{}';`));

    test('a decoy #alpha_app placed before the shortcode is never compiled', async ({ page }) => {
        await page.goto('/?page_id=' + portal.id);
        await page.waitForFunction(() => !!window.fluentSupportAppp);

        await expect(page.locator('body')).not.toContainText('fsdecoy 1337');
        await expect(page.locator('.fs_main_navbar')).toBeVisible();
    });

    test('the Logout link carries a usable nonce', async ({ page }) => {
        await page.goto('/?page_id=' + portal.id);

        const href = await page.locator('.fs_nav_container a.fs_item_logout').getAttribute('href');
        expect(href).not.toContain('&amp;');
        expect(new URL(href, baseURL).searchParams.get('_wpnonce')).toBeTruthy();
    });
});
