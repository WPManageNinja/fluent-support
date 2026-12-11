// @vitest-environment jsdom
// Deleting a response needs fst_delete_tickets on the server. The thread offered Delete to
// every agent who can manage tickets, so the others confirmed the warning and got an error.

import { describe, it, expect, vi, afterEach } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import DOMPurify from 'dompurify';

const empty = { render: () => null };
vi.mock('@/admin/Modules/Tickets/parts/_CustomFieldForm', () => ({ default: empty }));
vi.mock('@/admin/Components/TicketSourceBadge.vue', () => ({ default: empty }));
vi.mock('@/admin/Components/IconPack.vue', () => ({ default: empty }));
vi.mock('@/admin/Components/Icons/DynamicIcon.vue', () => ({ default: empty }));
vi.mock('@/admin/Components/CcList.vue', () => ({ default: empty }));
vi.mock('@/common/AttachmentPreviewDialog.vue', () => ({ default: empty }));
// The real one mounts its menu on first click; render the menu straight away.
vi.mock('@/admin/Components/LazyDropdown.vue', () => ({
    default: { render() { return h('div', [this.$slots.default?.(), this.$slots.dropdown?.()]); } }
}));

window.DOMPurify = DOMPurify;

const agent = { id: 2, full_name: 'Sam Agent', person_type: 'agent' };
const ticket = { id: 3, content: 'Help', created_at: '2026-11-20 10:00:00', customer: { full_name: 'Cara' } };
const conversations = [
    { id: 11, conversation_type: 'response', content: 'A reply', person: agent, created_at: '2026-11-20 11:00:00' },
    { id: 12, conversation_type: 'internal_info', content: 'closed the ticket', person: agent, created_at: '2026-11-20 12:00:00' },
];

const manage = ['fst_manage_own_tickets', 'fst_manage_unassigned_tickets', 'fst_manage_other_tickets'];

let app;

const mount = async ({ permissions, canManageTickets = true }) => {
    const { default: TicketThread } = await import('@/admin/Modules/Tickets/parts/_TicketThread.vue');
    const el = document.createElement('div');
    document.body.appendChild(el);

    app = createApp({ render: () => h(TicketThread, { ticket, conversations, canManageTickets }) });
    app.config.warnHandler = () => {};
    const slot = (tag) => ({ render() { return h(tag, this.$slots.default?.()); } });
    app.component('ElButton', slot('button'));
    app.component('ElIcon', slot('i'));
    app.component('ElDropdownMenu', slot('ul'));
    app.component('ElDropdownItem', slot('li'));
    app.directive('tip', {});
    Object.assign(app.config.globalProperties, {
        $t: (s) => s,
        $timeDiff: (s) => s,
        $siteFormat: (kind, fallback) => fallback,
        dateTimeFormat: (date) => date,
        has_pro: true,
        appVars: { me: { permissions }, can_edit_customer_messages: false },
    });
    app.mount(el);
    await nextTick();
    return el;
};

const items = (root) => [...root.querySelectorAll('li')].map((li) => li.textContent.trim());
const replyMenu = (el) => items(el.querySelector('.fs_msg_agent .fs_message_actions'));
const activityMenu = (el) => el.querySelector('.fs_activity_actions');

describe('ticket thread delete menu', () => {
    afterEach(() => {
        app?.unmount();
        document.body.innerHTML = '';
    });

    it('offers_delete_to_an_agent_who_can_delete_tickets', async () => {
        const el = await mount({ permissions: [...manage, 'fst_delete_tickets'] });

        expect(replyMenu(el)).toEqual(['Edit', 'Split Ticket', 'Delete']);
        expect(items(activityMenu(el))).toEqual(['Delete']);
    });

    it('hides_delete_from_an_agent_who_can_only_manage_tickets', async () => {
        const el = await mount({ permissions: manage });

        expect(replyMenu(el)).toEqual(['Edit', 'Split Ticket']);
        // Delete is the activity row's only action, so the whole menu goes.
        expect(activityMenu(el)).toBeNull();
    });

    it('hides_delete_from_an_agent_who_has_the_delete_permission_but_cannot_manage_tickets', async () => {
        const el = await mount({ permissions: ['fst_view_tickets', 'fst_delete_tickets'], canManageTickets: false });

        expect(el.querySelector('.fs_msg_agent .fs_message_actions')).toBeNull();
        expect(activityMenu(el)).toBeNull();
    });
});
