// The ticket list links: dashboard summary tiles (DashboardStatistics.vue),
// product tiles (TicketsByProduct.vue), agent waiting counts
// (AgentPerformance.vue), Personal Reports boxes (StatBox.vue) and its Waiting
// Tickets row (MyPerformanceReport.vue). Each opens the list with its filters,
// replacing any filter the list still holds; an info tip never opens it.
import { test, expect } from '@playwright/test';
import { adminPage, api, openTicketList, watchErrors } from '../lib/app.js';
import { reseed } from '../lib/lab.js';

const tile = (page, key) => page.locator('.fs_stat_card').filter({ has: page.locator('.fs_stat_label', { hasText: key }) });

async function openDashboard(page) {
    const loaded = api(page, 'GET', 'tickets/my_stats');
    await page.goto(adminPage + '#/');
    await loaded;
    await expect(page.locator('.fs_stats_grid .fs_stat_card').first()).toBeVisible();
}

test.describe('dashboard tiles', () => {
    let checkErrors;

    test.beforeAll(() => reseed());

    test.beforeEach(async ({ page }) => {
        checkErrors = watchErrors(page);
        // Leave a filter on the list, which a tile link must replace.
        await openTicketList(page);
        const loaded = api(page, 'GET', 'tickets');
        await page.getByRole('link', { name: /^Critical \d+$/ }).click();
        await loaded;
    });

    test.afterEach(() => checkErrors());

    for (const [label, statusType, mine, sameCount] of [
        ['New Tickets', 'new', true, true],
        ['Active Tickets', 'active', true, true],
        ['Unassigned Tickets', 'open', false, true],
        // The tile counts tickets closed today; the list shows every closed one.
        ['Closed Tickets', 'closed', true, false],
    ]) {
        test(`${label} opens the matching ticket list`, async ({ page }) => {
            await openDashboard(page);
            const card = tile(page, label);
            const count = Number(await card.locator('.fs_stat_number').innerText());

            const loaded = api(page, 'GET', 'tickets');
            // The number, not the centre: the centre can land on the info tip, which does not navigate
            await card.locator('.fs_stat_number').click();
            const response = await loaded;
            const params = new URL(response.url()).searchParams;
            const me = String(await page.evaluate(() => window.fluentSupportAdmin.me.id));

            expect(params.get('filters[status_type]')).toBe(statusType);
            expect(params.getAll('filters[agent_id][]')).toEqual([mine ? me : 'unassigned']);
            expect(params.getAll('filters[priority][]'), 'the earlier Critical view is gone').toEqual([]);
            expect(params.get('search') || '').toBe('');

            const total = (await response.json()).tickets.total;
            if (sameCount) {
                expect(total).toBe(count);
            } else {
                expect(total).toBeGreaterThanOrEqual(count);
            }
        });
    }

    test('a product tile opens its open tickets waiting for a reply', async ({ page }) => {
        await openDashboard(page);
        const card = page.locator('.fs_product_item_link').filter({ hasNotText: /\b0$/ }).first();
        await expect(card).toBeVisible();
        const count = Number(await card.locator('.fs_product_count').innerText());
        const product = (await card.locator('.fs_product_label').innerText()).trim();

        const loaded = api(page, 'GET', 'tickets');
        await card.click();
        const response = await loaded;
        const params = new URL(response.url()).searchParams;

        expect(params.get('filters[status_type]')).toBe('open');
        expect(params.get('filters[waiting_for_reply]')).toBe('yes');
        expect(params.getAll('filters[product_id][]')).toHaveLength(1);
        expect(params.getAll('filters[priority][]'), 'the earlier Critical view is gone').toEqual([]);
        expect((await response.json()).tickets.total).toBe(count);
        // The product filter shows the product's name, not its id
        await expect(page.locator('.fs_product_filter_select')).toContainText(product);
    });

    test("an agent's waiting count opens that agent's open tickets waiting for a reply", async ({ page }) => {
        await openDashboard(page);
        const row = page.locator('.fs_agent_stats_row').filter({ has: page.locator('.fs_agent_stat_link') }).first();
        await expect(row).toBeVisible();
        // The waiting count is the row's last, rightmost stat.
        await expect(row.locator('> *').last()).toHaveClass(/fs_agent_stat_link/);
        const link = row.locator('.fs_agent_stat_link');
        const count = Number((await link.innerText()).match(/\d+/)[0]);

        const loaded = api(page, 'GET', 'tickets');
        await link.click();
        const response = await loaded;
        const params = new URL(response.url()).searchParams;

        expect(params.get('filters[status_type]')).toBe('open');
        expect(params.get('filters[waiting_for_reply]')).toBe('yes');
        expect(params.getAll('filters[agent_id][]')).toHaveLength(1);
        expect(params.getAll('filters[priority][]'), 'the earlier Critical view is gone').toEqual([]);
        expect((await response.json()).tickets.total).toBe(count);
    });

    test('Personal Reports: Waiting Tickets opens my open tickets waiting for a reply', async ({ page }) => {
        const summary = api(page, 'GET', 'my-reports/my-summary');
        await page.goto(adminPage + '#/reports?tab=personal-reports');
        await summary;
        const row = page.locator('.fs_personal_performance_link');
        await expect(row).toContainText('Waiting Tickets');
        const count = Number(await row.locator('.fs_personal_performance_value').innerText());
        const me = String(await page.evaluate(() => window.fluentSupportAdmin.me.id));

        // Its info tip shows without opening the list.
        const tipOpened = page.waitForResponse((response) => /fluent-support\/v2\/tickets\?/.test(response.url()), { timeout: 3000 })
            .then(() => true, () => false);
        await row.locator('.fs_info_tip').click();
        expect(await tipOpened, 'clicking the tip opened the ticket list').toBe(false);

        const loaded = api(page, 'GET', 'tickets');
        await row.locator('.fs_personal_performance_value').click();
        const response = await loaded;
        const params = new URL(response.url()).searchParams;

        expect(params.get('filters[status_type]')).toBe('open');
        expect(params.get('filters[waiting_for_reply]')).toBe('yes');
        expect(params.getAll('filters[agent_id][]')).toEqual([me]);
        expect(params.getAll('filters[priority][]'), 'the earlier Critical view is gone').toEqual([]);
        expect((await response.json()).tickets.total).toBe(count);
    });

    for (const [label, statusType] of [['New Tickets', 'new'], ['Closed Tickets', 'closed'], ['Open Tickets', 'open']]) {
        test(`Personal Reports: ${label} opens my ${statusType} tickets`, async ({ page }) => {
            const stats = api(page, 'GET', 'reports/stats');
            await page.goto(adminPage + '#/reports?tab=personal-reports');
            await stats;
            const box = page.locator('.fs_stat_box').filter({ has: page.locator('.fs_stat_label', { hasText: label }) });
            await expect(box).toHaveClass(/fs_stat_box_link/);
            const count = Number(await box.locator('.fs_stat_value').innerText());
            const me = String(await page.evaluate(() => window.fluentSupportAdmin.me.id));

            const loaded = api(page, 'GET', 'tickets');
            await box.locator('.fs_stat_value').click();
            const response = await loaded;
            const params = new URL(response.url()).searchParams;

            expect(params.get('filters[status_type]')).toBe(statusType);
            expect(params.getAll('filters[agent_id][]')).toEqual([me]);
            expect(params.getAll('filters[priority][]'), 'the earlier Critical view is gone').toEqual([]);
            // The box counts the date range; the list has no date filter, so it shows tickets of any date.
            expect((await response.json()).tickets.total).toBeGreaterThanOrEqual(count);
        });
    }

    test('Personal Reports: a box info tip does not open the list, and Total Responses is not a link', async ({ page }) => {
        const stats = api(page, 'GET', 'reports/stats');
        await page.goto(adminPage + '#/reports?tab=personal-reports');
        await stats;
        const boxOf = (label) => page.locator('.fs_stat_box').filter({ has: page.locator('.fs_stat_label', { hasText: label }) });
        await expect(boxOf('Total Responses')).not.toHaveClass(/fs_stat_box_link/);

        const listLoaded = page.waitForResponse((response) => /fluent-support\/v2\/tickets\?/.test(response.url()), { timeout: 3000 })
            .then(() => true, () => false);
        await boxOf('New Tickets').locator('.fs_info_tip').click();
        expect(await listLoaded, 'clicking the tip opened the ticket list').toBe(false);
    });

    test('the info tip explains a tile without opening its list', async ({ page }) => {
        await openDashboard(page);
        const tip = tile(page, 'Closed Tickets').locator('.fs_info_tip');
        await tip.hover();
        await expect(page.locator('.el-popper', { hasText: 'Your tickets closed today.' })).toBeVisible();

        // No ticket list request may follow the click.
        const listLoaded = page.waitForResponse((response) => /fluent-support\/v2\/tickets\?/.test(response.url()), { timeout: 3000 })
            .then(() => true, () => false);
        await tip.click();
        expect(await listLoaded, 'clicking the tip opened the ticket list').toBe(false);
        expect(new URL(page.url()).hash).toBe('#/');
    });

    test('reply tiles are not links', async ({ page }) => {
        await openDashboard(page);
        await expect(tile(page, 'Total Responses')).not.toHaveClass(/fs_stat_card_link/);
        await expect(tile(page, 'Interactions')).not.toHaveClass(/fs_stat_card_link/);
        await expect(page.locator('a.fs_stat_card')).toHaveCount(4);
    });
});
