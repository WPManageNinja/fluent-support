// @vitest-environment jsdom
// "Date and Time Format": Fluent Support changes no date; WordPress uses the Day.js formats PHP
// sends, and one it could not convert (empty) keeps the app's own.
import { describe, it, expect, afterEach, vi } from 'vitest';
import dayjs from 'dayjs';
import 'dayjs/locale/en-gb';
import { siteFormat } from '@/common/wpDateFormat';
import { formatUtcTime } from '@/common/dateTime';
import { formatDateRangeForDisplay } from '@/admin/Modules/Reports/Utils/reportHelpers';
import FluentFramework from '@/admin/Bits/FluentFramework';

// Rest.js wires jQuery ajax handlers on import; the date helpers never call it.
vi.mock('@/admin/Bits/Rest', () => ({ default: {} }));

const helpers = FluentFramework.prototype;
const on = (formats) => { window.fluentSupportAdmin = { date_i18n: { formats } }; };
const german = { date: 'DD/MM/YYYY', date_medium: 'D. MMM YYYY', date_short: 'D. MMM', time: 'HH:mm', date_time: 'DD/MM/YYYY HH:mm' };

afterEach(() => { delete window.fluentSupportAdmin; });

describe('WordPress date formats', () => {
    it('changes nothing while the setting is off', () => {
        for (const off of [undefined, {}, { date_i18n: { formats: [] } }]) {
            window.fluentSupportAdmin = off;
            for (const kind of ['date', 'medium', 'short', 'time', 'datetime']) {
                expect(siteFormat(kind, 'DD MMM YYYY')).toBe('DD MMM YYYY');
            }
            expect(helpers.smartDate('2025-03-04 15:00:00', true)).toBe('4 Mar, 2025');
            expect(helpers.smartDate(`${dayjs().year()}-03-04 15:00:00`, true)).toBe('4 Mar, 03:00 pm');
            expect(helpers.dateTimeFormat('2026-05-04 13:07:09', siteFormat('datetime', 'YYYY-MM-DD HH:mm:ss'))).toBe('2026-05-04 13:07:09');
            expect(formatDateRangeForDisplay(['2026-11-01', '2026-11-23'])).toBe('Nov 01 - 23 2026');
            expect(formatUtcTime(1793264400)).toBe('Thu, Oct 29 · 9:00 AM UTC');
            expect(formatUtcTime(1793264400, true)).toBe('Thu 9:00 AM UTC');
        }
    });

    it('uses the site formats while it is on', () => {
        on(german);
        expect(dayjs('2026-05-27 13:11').format(siteFormat('datetime', 'x'))).toBe('27/05/2026 13:11');
        expect(helpers.smartDate('2025-03-04 15:00:00')).toBe('04/03/2025');
        expect(helpers.smartDate(`${dayjs().year()}-03-04 15:00:00`, true)).toBe('4. Mar, 15:00');
        expect(formatDateRangeForDisplay(['2026-11-01', '2026-11-23'])).toBe('1. Nov 2026 - 23. Nov 2026');
        expect(formatUtcTime(1793264400)).toBe('Thu, 29. Oct · 09:00 UTC');
    });

    it('prints the ordinal day', () => {
        on({ date: 'Do MMMM' });
        expect(dayjs('2026-05-04').format(siteFormat('date', 'x'))).toBe('4th May');
    });

    it('keeps the fallback for the part that cannot be converted', () => {
        on({ date: '', time: 'HH:mm', date_time: '' });
        expect(siteFormat('date', 'DD MMM YYYY')).toBe('DD MMM YYYY');
        expect(siteFormat('time', 'h:mm A')).toBe('HH:mm');
        expect(siteFormat('datetime', 'DD MMM YYYY, hh:mm A')).toBe('DD MMM YYYY, hh:mm A');
    });
});
