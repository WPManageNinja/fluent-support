// Dates in the agent app follow the agent's WordPress language:
// relative times in the thread and the date picker's weekday names and week start.
// Needs the German core language pack in the lab: bash tests/bin/lab wp language core install de_DE
import { test, expect } from '@playwright/test';
import { adminPage, fixtures, openTicket, typeInComposer, watchErrors } from '../lib/app.js';
import { php, reseed } from '../lib/lab.js';

test.describe('date locale', () => {
    let fx;
    let checkErrors;

    test.beforeAll(() => {
        reseed();
        const installed = php(`echo wp_json_encode(['installed' => in_array('de_DE', get_available_languages(), true)]);`);
        test.skip(!installed.installed, 'de_DE core language pack is not installed in the lab');
        // The admin user's profile language, not the site language.
        php(`$s = \\FluentSupport\\App\\Services\\Helper::getOption('global_business_settings', []); $s['date_time_format_source'] = 'wordpress'; \\FluentSupport\\App\\Services\\Helper::updateOption('global_business_settings', $s); update_user_meta(1, 'locale', 'de_DE'); echo wp_json_encode(['locale' => get_user_locale(1)]);`);
    });

    test.afterAll(() => {
        php(`delete_user_meta(1, 'locale'); echo wp_json_encode(['ok' => true]);`);
    });

    test.beforeEach(async ({ page }) => {
        fx = fixtures();
        checkErrors = watchErrors(page);
    });

    test.afterEach(() => checkErrors());

    test('shows relative times in the agent language', async ({ page }) => {
        await openTicket(page, fx.ticket_view);

        const stamps = page.locator('.fs_threads_container .fs_message_timestamp');
        await expect(stamps.first()).toBeVisible();
        await expect(stamps.first()).toContainText(/^\s*vor /);
        await expect(stamps.first()).not.toContainText('ago');
    });

    test('shows the date picker weekdays in the agent language, from the site week start', async ({ page }) => {
        const startOfWeek = php(`echo wp_json_encode(['day' => (int) get_option('start_of_week')]);`).day;
        const german = ['So.', 'Mo.', 'Di.', 'Mi.', 'Do.', 'Fr.', 'Sa.'];

        await page.goto(adminPage + '#/reports');
        await page.locator('.fs_date_range_picker').first().click();

        const weekdays = page.getByRole('columnheader');
        await expect(weekdays.first()).toHaveText(german[startOfWeek]);
        await expect(weekdays.nth(1)).toHaveText(german[(startOfWeek + 1) % 7]);
    });

    test('changes nothing for an English agent but the picker week start', async ({ page }) => {
        php(`delete_user_meta(1, 'locale'); echo '[]';`);
        await openTicket(page, fx.ticket_view);
        await expect(page.locator('.fs_threads_container .fs_message_timestamp').first()).toContainText('ago');

        await page.goto(adminPage + '#/reports');
        await page.locator('.fs_date_range_picker').first().click();
        const startOfWeek = php(`echo wp_json_encode(['day' => (int) get_option('start_of_week')]);`).day;
        await expect(page.getByRole('columnheader').first()).toHaveText(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][startOfWeek]);
    });

    test('schedules a reply for the time shown', async ({ page }) => {
        php(`update_user_meta(1, 'locale', 'de_DE'); echo '[]';`);
        await openTicket(page, fx.ticket_view);
        await page.locator('.fs_composer_prompt_reply').click();
        await typeInComposer(page, `Scheduled ${fx.marker}`);
        await page.locator('.fs_reply_split_toggle').click();
        await page.locator('.fs_schedule_menu_item').first().click();
        await expect(page.locator('.fs_schedule_tile_value').nth(1)).toHaveText('9:00 AM');

        const sent = page.waitForRequest(request => request.method() === 'POST' && (request.postData() || '').includes('scheduled_at'));
        await page.locator('.fs_schedule_submit').click();
        const at = /scheduled_at[^0-9]*(\d{10})/.exec((await sent).postData())[1];
        expect(new Date(Number(at) * 1000).toISOString()).toMatch(/T09:00:00/);
    });
});
