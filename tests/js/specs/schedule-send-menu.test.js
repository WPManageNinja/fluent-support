// @vitest-environment jsdom
// The ▾ schedule menu: a ticket holds one scheduled reply, so with one pending the menu
// shows that reply instead of scheduling another, and only the reply being edited can be rescheduled.

import { describe, it, expect, afterEach } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import dayjs from 'dayjs';
import 'dayjs/locale/en-gb';
import { configureSiteDateLocale } from '@/admin/Bits/siteDate';

// Thu, Oct 29 2026 09:00 UTC
const pendingAt = 1793264400;
const pending = { id: 7, schedule: { scheduled_at: pendingAt, close_ticket: 'no' } };

let app;
let editRequests;
let submitted;

const mount = async (props) => {
    const { default: ScheduleSendMenu } = await import('@/admin/Modules/Tickets/parts/_ScheduleSendMenu.vue');
    const el = document.createElement('div');
    document.body.appendChild(el);
    editRequests = 0;
    submitted = null;

    app = createApp({
        render: () => h(ScheduleSendMenu, {
            mode: 'pro', busy: false, disabled: false, needsText: false, ...props,
            onEditPending: () => editRequests++,
            onSubmit: timestamp => { submitted = timestamp; }
        })
    });
    app.config.warnHandler = () => {};
    app.component('ElPopover', { render() { return h('div', [this.$slots.reference?.(), this.$slots.default?.()]); } });
    app.component('ElButton', {
        props: ['disabled'],
        emits: ['click'],
        render() {
            return h('button', { disabled: this.disabled, onClick: () => !this.disabled && this.$emit('click') }, this.$slots.default?.());
        }
    });
    app.config.globalProperties.$t = (s, ...args) => args.reduce((out, arg) => out.replace('%s', arg), s);
    app.mount(el);
    await nextTick();
    return el;
};

const menuItem = (el) => el.querySelector('.fs_schedule_menu button');

describe('schedule send menu', () => {
    afterEach(() => {
        app?.unmount();
        document.body.innerHTML = '';
    });

    it('opens_the_time_form_when_the_ticket_has_no_scheduled_reply', async () => {
        const el = await mount({});

        expect(el.querySelector('.fs_schedule_blocked')).toBeNull();
        expect(menuItem(el).textContent).toContain('Send it later at a time you pick');

        menuItem(el).click();
        await nextTick();

        expect(el.querySelector('.fs_schedule_form')).not.toBeNull();
    });

    it('shows_the_pending_reply_instead_of_scheduling_a_second_one', async () => {
        const el = await mount({ blocked: pending, canEdit: true });
        const card = el.querySelector('.fs_schedule_blocked');

        expect(menuItem(el)).toBeNull();
        expect(el.querySelector('.fs_schedule_form')).toBeNull();
        expect(card.textContent).toContain('Reply already scheduled');
        expect(card.textContent).toContain('Sends Thu, Oct 29 · 9:00 AM UTC');

        card.querySelector('button').click();
        await nextTick();

        expect(editRequests).toBe(1);
    });

    it('offers_no_edit_button_to_an_agent_who_cannot_change_the_reply', async () => {
        const el = await mount({ blocked: pending, canEdit: false });
        const card = el.querySelector('.fs_schedule_blocked');

        expect(card.querySelector('button')).toBeNull();
        expect(card.textContent).toContain('A ticket can have one scheduled reply. Edit or cancel it to schedule this one.');
    });

    it('offers_reschedule_only_for_the_reply_being_edited', async () => {
        const el = await mount({ pending });

        expect(el.querySelector('.fs_schedule_blocked')).toBeNull();
        expect(menuItem(el).textContent).toContain('Reschedule…');
        expect(menuItem(el).textContent).toContain('Currently Thu 9:00 AM UTC');
    });

    // The form reads its own time text back, so the text must not depend on translated AM/PM.
    it.each(['en_US', 'de_DE', 'zh_CN', 'bn_BD', 'ar'])('schedules_the_shown_time_in_%s', async (locale) => {
        const names = (n) => Array.from({ length: n }, (_, i) => 'n' + i);
        window.fluentSupportAdmin = { date_i18n: { meridiem: { am: 'x', pm: 'x', AM: 'x', PM: 'x' }, locale, start_of_week: 1, months: names(12), monthsShort: names(12), weekdays: names(7), weekdaysShort: names(7) } };
        dayjs.locale('en-gb');
        configureSiteDateLocale();

        try {
            const el = await mount({});
            menuItem(el).click();
            await nextTick();

            expect(el.querySelectorAll('.fs_schedule_tile_value')[1].textContent).toBe('9:00 AM');
            [...el.querySelectorAll('.fs_schedule_form button')].pop().click();
            expect(submitted).toBe(dayjs.utc().add(1, 'day').hour(9).minute(0).second(0).unix());
        } finally {
            dayjs.locale('en-gb');
            delete window.fluentSupportAdmin;
        }
    });

    it('reschedules_an_afternoon_reply_at_the_same_time', async () => {
        const at = dayjs.utc().add(2, 'day').hour(15).minute(30).second(0).unix();
        const el = await mount({ pending: { id: 7, schedule: { scheduled_at: at, close_ticket: 'no' } } });
        menuItem(el).click();
        await nextTick();
        [...el.querySelectorAll('.fs_schedule_form button')].pop().click();
        expect(submitted).toBe(at);
    });
});
