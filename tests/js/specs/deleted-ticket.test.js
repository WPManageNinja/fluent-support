// @vitest-environment jsdom
// Opening a deleted ticket ends on a "no longer exists" page in both apps, with
// no error notice and no endless loading placeholder.

import { describe, it, expect, vi } from 'vitest';

vi.mock('@/admin/Components/IconPack.vue', () => ({ default: { render: () => null } }));

let getTicket;
let getDraft;
vi.mock('@/admin/services/ticketService', () => ({
    default: { get: (...args) => getTicket(...args), draft: (...args) => getDraft(...args) },
}));

const noop = () => jq;
const jq = new Proxy(noop, { get: () => noop });
globalThis.jQuery = jq;
globalThis.window.jQuery = jq;
vi.spyOn(console, 'warn').mockImplementation(() => {});
vi.spyOn(console, 'log').mockImplementation(() => {});

const gone = () => Promise.reject({ code: 'fs_ticket_not_found', message: 'This ticket no longer exists.', xhr_status: 404 });

const adminContext = async (over = {}) => {
    const { default: ViewTicket } = await import('@/admin/Modules/Tickets/ViewTicket.vue');
    const ctx = {
        ticket_id: '7', ticket: {}, ticketNotFound: '', switchingTicket: false, loading: false,
        appVars: { enable_draft_mode: 'yes' },
        hasUnsentReply: () => false,
        $t: (s) => s, $setTitle: vi.fn(), $handleError: vi.fn(),
        ...over,
    };
    ctx.fetchDraft = ViewTicket.methods.fetchDraft.bind(ctx);
    getTicket = gone;
    getDraft = gone;
    return { ctx, load: () => ViewTicket.methods.fetchTicket.call(ctx) };
};

describe('agent ticket view', () => {
    it('shows the not-found page for a deleted ticket', async () => {
        const { ctx, load } = await adminContext();
        await load();
        expect(ctx.ticketNotFound).toBe('This ticket no longer exists.');
        expect(ctx.loading).toBe(false);
        expect(ctx.$handleError).not.toHaveBeenCalled();
    });

    it('replaces a ticket on screen that was deleted meanwhile', async () => {
        const { ctx, load } = await adminContext({ ticket: { id: 7 } });
        await load();
        expect(ctx.ticket).toEqual({});
        expect(ctx.ticketNotFound).not.toBe('');
    });

    it('keeps a reply being written and shows a notice instead', async () => {
        const { ctx, load } = await adminContext({ ticket: { id: 7 }, hasUnsentReply: () => true });
        await load();
        expect(ctx.ticket.id).toBe(7);
        expect(ctx.ticketNotFound).toBe('');
        expect(ctx.$handleError).toHaveBeenCalledOnce();
    });

    it('keeps a reply set aside while a scheduled reply is edited', async () => {
        const { default: ViewTicket } = await import('@/admin/Modules/Tickets/ViewTicket.vue');
        const { ctx, load } = await adminContext({
            ticket: { id: 7 }, show_response_box: 'response',
            $refs: { createResponse: { response_body: '', attachments: [], stashedComposer: { body: '<p>Mine</p>', attachments: [] } } },
        });
        ctx.hasUnsentReply = ViewTicket.methods.hasUnsentReply.bind(ctx);
        await load();
        expect(ctx.ticket.id).toBe(7);
        expect(ctx.ticketNotFound).toBe('');
    });

    it('does not call a missing route a deleted ticket', async () => {
        const { ctx, load } = await adminContext({ ticket: { id: 7 }, appVars: {} });
        getTicket = () => Promise.reject({ code: 'rest_no_route', message: 'No route', xhr_status: 404 });
        await load();
        expect(ctx.ticket.id).toBe(7);
        expect(ctx.ticketNotFound).toBe('');
        expect(ctx.$handleError).toHaveBeenCalledOnce();
    });

    it('still reports other errors', async () => {
        const { ctx, load } = await adminContext();
        getTicket = () => Promise.reject({ message: 'No', xhr_status: 403 });
        await load();
        expect(ctx.ticketNotFound).toBe('');
        expect(ctx.$handleError).toHaveBeenCalledOnce();
    });
});

describe('portal ticket view', () => {
    const load = async (error, ticket = false, $refs = {}) => {
        const { default: Ticket } = await import('@/customer_portal/components/Ticket.vue');
        const ctx = {
            ticket_id: '7', ticket, $refs, error_message: '', appVars: {}, fetching: false,
            $t: (s) => s, $get: () => Promise.reject(error), $handleError: vi.fn(),
        };
        Ticket.methods.fetchTicket.call(ctx);
        await new Promise((r) => setTimeout(r));
        return ctx;
    };

    it('shows the message for a deleted ticket, also when it was on screen', async () => {
        const ctx = await load({ code: 'fs_ticket_not_found', message: 'x', xhr_status: 404 }, { id: 7 });
        expect(ctx.ticket).toBe(false);
        expect(ctx.error_message).toBe('This ticket no longer exists or you do not have access to it.');
        expect(ctx.$handleError).not.toHaveBeenCalled();
    });

    it('keeps the thread and a reply being written, with a notice', async () => {
        const ctx = await load({ code: 'fs_ticket_not_found', message: 'x', xhr_status: 404 }, { id: 7 }, { inlineReply: { hasUnsentReply: () => true } });
        expect(ctx.ticket.id).toBe(7);
        expect(ctx.$handleError).toHaveBeenCalledOnce();
    });

    it('replaces the thread when the reply box is empty', async () => {
        const ctx = await load({ code: 'fs_ticket_not_found', message: 'x', xhr_status: 404 }, { id: 7 }, { inlineReply: { hasUnsentReply: () => false } });
        expect(ctx.ticket).toBe(false);
    });

    it('keeps the thread when the route is missing', async () => {
        const ctx = await load({ code: 'rest_no_route', message: 'No route', xhr_status: 404 }, { id: 7 });
        expect(ctx.ticket.id).toBe(7);
        expect(ctx.$handleError).toHaveBeenCalledOnce();
    });

    it('shows the server message for other errors', async () => {
        const ctx = await load({ message: 'Blocked', xhr_status: 403 });
        expect(ctx.error_message).toBe('Blocked');
        expect(ctx.$handleError).toHaveBeenCalledOnce();
    });
});

describe('portal reply box', () => {
    const reply = async (error) => {
        const { default: InlineReply } = await import('@/customer_portal/components/InlineReply.vue');
        const ctx = {
            ...InlineReply.data(), ticket: { id: 7 }, appVars: {}, response_body: '<p>Typed</p>', is_focused: true,
            $post: () => Promise.reject(error), $emit: vi.fn(),
        };
        InlineReply.methods.reply.call(ctx);
        await new Promise((r) => setTimeout(r));
        return ctx;
    };

    it('shows the message for a deleted ticket and keeps the text', async () => {
        const ctx = await reply({ code: 'fs_ticket_not_found', message: 'Gone', xhr_status: 404 });
        expect(ctx.errors.get('permission_error')).toBe('Gone');
        expect(ctx.response_body).toBe('<p>Typed</p>');
        expect(ctx.creating).toBe(false);
    });

    it('knows when it holds something to send', async () => {
        const { default: InlineReply } = await import('@/customer_portal/components/InlineReply.vue');
        const unsent = (response_body, attachments = []) => InlineReply.methods.hasUnsentReply.call({ response_body, attachments });
        expect(unsent('<p>Hello</p>')).toBe(true);
        expect(unsent('<p><img src="a.png"></p>')).toBe(true);
        expect(unsent('', ['hash'])).toBe(true);
        expect(unsent('<p>&nbsp;</p><p><br></p>')).toBe(false);
    });

    it('still shows a field error', async () => {
        const ctx = await reply({ content: { required: 'Reply content is required' }, xhr_status: 422 });
        expect(ctx.errors.get('content')).toBe('Reply content is required');
        expect(ctx.errors.get('permission_error')).toBeUndefined();
    });
});

describe('portal attachment', () => {
    it('shows the server message for a refused upload', async () => {
        const { default: AttachmentForm } = await import('@/customer_portal/components/_AttachmentForm.vue');
        const ctx = { error_message: '' };
        AttachmentForm.methods.handleError.call(ctx, { message: JSON.stringify({ code: 'fs_ticket_not_found', message: 'Gone' }) }, { name: 'a.txt' });
        expect(ctx.error_message).toBe('a.txt: Gone');
    });
});

describe('shortcuts on the not-found page', () => {
    it('only step and refresh', async () => {
        const { default: ViewTicket } = await import('@/admin/Modules/Tickets/ViewTicket.vue');
        const ctx = {
            ticketNotFound: 'Gone', switchingTicket: false, has_pro: true, canManageTickets: true, show_watcher_modal: false,
            toggleReplyResponseBox: vi.fn(), toggleNoteResponseBox: vi.fn(), openMerge: vi.fn(), closeTicketFromShortcut: vi.fn(),
            fetchTicket: vi.fn(), goToAdjacentTicket: vi.fn(),
        };
        const press = (code) => ViewTicket.methods.handleKeydown.call(ctx, {
            code, metaKey: true, ctrlKey: true, altKey: true, shiftKey: true, target: document.body, preventDefault: () => {},
        });
        ['KeyR', 'KeyN', 'KeyM', 'KeyB', 'KeyX', 'KeyQ', 'ArrowDown'].forEach(press);

        [ctx.toggleReplyResponseBox, ctx.toggleNoteResponseBox, ctx.openMerge, ctx.closeTicketFromShortcut]
            .forEach((action) => expect(action).not.toHaveBeenCalled());
        expect(ctx.show_watcher_modal).toBe(false);
        expect(ctx.fetchTicket).toHaveBeenCalledOnce();
        expect(ctx.goToAdjacentTicket).toHaveBeenCalledWith(1);
    });
});

describe('people watching poll', () => {
    const poll = async (error) => {
        const { default: ActiveAgents } = await import('@/admin/Modules/Tickets/_active_agents.vue');
        const ctx = { ticket_id: 7, ticket: {}, loading: false, app_off: false, scheduleNextEvent: vi.fn() };
        const request = {
            then: () => request,
            catch: (cb) => { cb(error); return request; },
            always: (cb) => { cb(); return request; },
        };
        ctx.$get = () => request;
        vi.spyOn(console, 'error').mockImplementation(() => {});
        ActiveAgents.methods.activityOn.call(ctx);
        return ctx;
    };

    it('stops for a deleted ticket', async () => {
        const ctx = await poll({ code: 'fs_ticket_not_found', xhr_status: 404 });
        expect(ctx.app_off).toBe(true);
        expect(ctx.scheduleNextEvent).not.toHaveBeenCalled();
    });

    it('keeps going after another 404', async () => {
        const ctx = await poll({ code: 'rest_no_route', xhr_status: 404 });
        expect(ctx.app_off).toBe(false);
        expect(ctx.scheduleNextEvent).toHaveBeenCalledWith(true);
    });
});
