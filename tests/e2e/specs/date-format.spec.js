// "Date and Time Format" in Global Settings: WordPress (Settings > General) by default,
// or Fluent Support's own formats.
import { test, expect } from '@playwright/test';
import { adminPage, fixtures, openTicket, watchErrors } from '../lib/app.js';
import { php, reseed } from '../lib/lab.js';

const option = `\\FluentSupport\\App\\Services\\Helper`;
const setSetting = value => php(`$s = ${option}::getOption('global_business_settings', []); $s['date_time_format_source'] = '${value}'; ${option}::updateOption('global_business_settings', $s); echo '[]';`);

test.describe('WordPress date formats', () => {
    let saved;
    let checkErrors;

    test.beforeAll(() => {
        reseed();
        saved = php(`echo wp_json_encode(['date' => get_option('date_format'), 'time' => get_option('time_format'), 'settings' => ${option}::getOption('global_business_settings', [])]);`);
        php(`update_option('date_format', 'd/m/Y'); update_option('time_format', 'H:i'); echo '[]';`);
    });

    test.afterAll(() => {
        const settings = Buffer.from(JSON.stringify(saved.settings)).toString('base64');
        php(`update_option('date_format', base64_decode('${Buffer.from(saved.date).toString('base64')}')); update_option('time_format', base64_decode('${Buffer.from(saved.time).toString('base64')}')); ${option}::updateOption('global_business_settings', json_decode(base64_decode('${settings}'), true)); echo '[]';`);
    });

    test.beforeEach(({ page }) => { checkErrors = watchErrors(page); });
    test.afterEach(() => checkErrors());

    const created = page => page.locator('.fs_message_timestamp').first();

    test('keeps the old dates for a site that chose Fluent Support', async ({ page }) => {
        setSetting('fluent_support');
        await openTicket(page, fixtures().ticket_view);
        await expect(created(page)).toHaveAttribute('title', /\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/);
        await page.goto(adminPage + '#/customers');
        await expect(page.locator('.el-table__row').first()).toContainText(/\d{2} [A-Z][a-z]{2} \d{4}/);
    });

    test('an admin chooses WordPress and every screen follows', async ({ page }) => {
        setSetting('fluent_support');
        await page.goto(adminPage + '#/settings');
        await page.locator('.el-radio', { hasText: /^WordPress$/ }).click();
        const save = page.waitForResponse(r => r.url().includes('/settings') && r.request().method() === 'POST');
        await page.locator('.fs_save_settings_btn').first().click();
        expect((await save).status()).toBe(200);

        await page.goto('about:blank');
        await openTicket(page, fixtures().ticket_view);
        await expect(created(page)).toHaveAttribute('title', /\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}$/);
        await page.goto(adminPage + '#/customers');
        await expect(page.locator('.el-table__row').first()).toContainText(/\d{2}\/\d{2}\/\d{4}/);
    });

    test('shows the stored time without shifting it', async ({ page }) => {
        setSetting('wordpress');
        const id = fixtures().ticket_view;
        const expected = php(`$t = \\FluentSupport\\App\\Models\\Ticket::find(${id}); echo wp_json_encode(['at' => date('d/m/Y H:i', strtotime($t->created_at))]);`).at;
        await openTicket(page, id);
        await expect(page.locator('.fs_thread_starter .fs_message_timestamp')).toHaveAttribute('title', new RegExp(expected + '$'));
    });
});
