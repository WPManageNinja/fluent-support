// @vitest-environment jsdom
// Admin app dates follow the WordPress language: WordPress names, translated relative
// times. English sites and report week ranges must not change.
import { describe, it, expect, beforeEach, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import en from 'element-plus/es/locale/lang/en';
import enGb from 'dayjs/locale/en-gb';

// Rest.js wires jQuery ajax handlers on import; the date helpers never call it.
vi.mock('@/admin/Bits/Rest', () => ({ default: {} }));

// What DateStrings::all() returns on a de_DE WordPress 7.1 site without a plugin translation.
const german = {
    locale: 'de_DE',
    start_of_week: 1,
    months: ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
    monthsShort: ['Jan.', 'Feb.', 'März', 'Apr.', 'Mai', 'Juni', 'Juli', 'Aug.', 'Sep.', 'Okt.', 'Nov.', 'Dez.'],
    weekdays: ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'],
    weekdaysShort: ['So.', 'Mo.', 'Di.', 'Mi.', 'Do.', 'Fr.', 'Sa.'],
    meridiem: { am: 'a.m.', pm: 'p.m.', AM: 'a.m.', PM: 'p.m.' },
    monthsGenitive: [],
    datepicker: { now: 'Jetzt', confirm: 'OK', clear: 'Leeren' },
    relative: {
        future: 'in %s', past: 'vor %s', s: 'eine Sekunde', ss: '%d\u00a0Sekunden', m: 'eine Minute', mm: '%d Minuten', h: 'eine Stunde', hh: '%d Stunden',
        d: 'ein Tag', dd: '%d Tagen', M: 'ein Monat', MM: '%d Monaten', y: 'ein Jahr', yy: '%d Jahren'
    }
};

// The app edits dayjs's shared en-gb once per page; each boot here starts from the original.
const pristine = { ...enGb };
let dayjs, siteDate, helpers;

function boot(dateLocale) {
    window.fluentSupportAdmin = { server_time: '2026-01-02 12:00:00', date_i18n: dateLocale };
    delete dayjs.Ls['en-gb'].meridiem;
    Object.assign(dayjs.Ls['en-gb'], pristine);
    siteDate.configureSiteDateLocale();
}

const ago = (n, unit) => dayjs('2026-01-02 12:00:00').subtract(n, unit).from(dayjs('2026-01-02 12:00:00'));
const weekStart = () => dayjs('2026-08-05').startOf('week').format('YYYY-MM-DD');

describe('site date locale', () => {
    beforeEach(async () => {
        delete window.fluentSupportAdmin;
        vi.resetModules();
        dayjs = (await import('dayjs')).default;
        siteDate = await import('@/admin/Bits/siteDate');
        helpers = (await import('@/admin/Bits/FluentFramework')).default.prototype;
    });

    it('writes German relative times and names and AM/PM through the app helpers', () => {
        boot(german);

        expect(helpers.humanDiffTime('2026-01-02 10:00:00')).toBe('vor 2 Stunden');
        expect(helpers.humanDiffTime('2025-12-28 12:00:00')).toBe('vor 5 Tagen');
        expect(helpers.smartDate('2025-03-04 10:00:00')).toBe('4 März, 2025');
        expect(dayjs('2026-08-03 15:11').format('dddd, h:mm A')).toBe('Montag, 3:11 p.m.');
        expect(dayjs('2026-05-27 13:11').format('YYYY-MM-DD HH:mm')).toBe('2026-05-27 13:11');
    });

    it('declines the month after a day, as WordPress does, where the language needs it', () => {
        const genitive = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
        const months = ['Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];
        const date = () => dayjs('2026-11-02');

        boot({ ...german, locale: 'ru_RU', months, monthsGenitive: genitive });
        expect(['D MMMM YYYY', 'DD. MMMM', 'dddd, D MMMM'].map(f => date().format(f))).toEqual(['2 ноября 2026', '02. ноября', 'Montag, 2 ноября']);
        expect(['MMMM YYYY', 'MMMM', 'dddd MMMM', 'D/MMMM'].map(f => date().format(f))).toEqual(['Ноябрь 2026', 'Ноябрь', 'Montag Ноябрь', '2/Ноябрь']);
        expect(siteDate.siteCalendarLocale().el.datepicker.month11).toBe('Ноябрь');

        boot({ ...german, locale: 'ru_RU', months, monthsGenitive: genitive.map((name, index) => index === 10 ? '' : name) });
        expect(date().format('D MMMM')).toBe('2 Ноябрь');
        boot(german);
        expect(date().format('D MMMM')).toBe('2 November');
    });

    it('does not decline a month with letters attached, as in the Finnish "j. F\\t\\a Y"', () => {
        boot({ ...german, locale: 'fi', months: Array(12).fill('joulukuu'), monthsGenitive: Array(12).fill('joulukuun') });
        const date = dayjs('2026-12-31');
        expect(['D. MMMM[t][a] YYYY', 'D MMMMта', 'D MMMM[2]'].map(f => date.format(f))).toEqual(['31. joulukuuta 2026', '31 joulukuuта', '31 joulukuu2']);
        expect(['D. MMMM', 'D MMMM, YYYY', 'D MMMM[.]', 'D MMMM[ ][t]'].map(f => date.format(f))).toEqual(['31. joulukuun', '31 joulukuun, 2026', '31 joulukuun.', '31 joulukuun t']);
    });

    it('fills the count whatever placeholder the translation uses', () => {
        boot({ ...german, relative: { ...german.relative, past: 'vor %1$s', s: '%s Sekunde', ss: '%1$d Sekunden', hh: '%s Stunden', dd: '%1$d Tagen' } });
        expect([ago(0, 'second'), ago(1, 'second'), ago(9, 'second'), ago(5, 'hour'), ago(5, 'day')])
            .toEqual(['vor 0 Sekunde', 'vor 1 Sekunde', 'vor 9 Sekunden', 'vor 5 Stunden', 'vor 5 Tagen']);
    });

    it('keeps the short and long AM/PM of the language apart', () => {
        boot({ ...german, locale: 'ar', meridiem: { am: 'ص', pm: 'م', AM: 'صباحًا', PM: 'مساءً' } });
        expect(dayjs('2026-01-02 09:00').format('a|A')).toBe('ص|صباحًا');
        expect(dayjs('2026-01-02 21:00').format('a|A')).toBe('م|مساءً');
        boot({ ...german, locale: 'ar', meridiem: {} });
        expect(dayjs('2026-01-02 21:00').format('a|A')).toBe('pm|PM');
    });

    it('says how many seconds, not one, with the WordPress text', () => {
        boot(german);
        expect([ago(0, 'second'), ago(1, 'second'), ago(2, 'second'), ago(40, 'second')])
            .toEqual(['vor eine Sekunde', 'vor eine Sekunde', 'vor 2\u00a0Sekunden', 'vor 40\u00a0Sekunden']);
        expect(ago(-40, 'second')).toBe('in 40\u00a0Sekunden');
    });

    it('uses the plugin text for seconds as it is', () => {
        const { ss, ...relative } = german.relative;
        boot({ ...german, relative: { ...relative, s: 'ein paar Sekunden' } });
        expect(ago(40, 'second')).toBe('vor ein paar Sekunden');
    });

    it('takes the English name for a hole, which would crash dayjs', () => {
        boot({ ...german, months: german.months.map((name, index) => index === 7 ? '' : name), weekdaysShort: ['', ...german.weekdaysShort.slice(1)] });
        expect(dayjs('2026-08-02').format('MMMM ddd')).toBe('August Sun');
        expect(siteDate.siteCalendarLocale().el.datepicker.weeks.sun).toBe('Sun');
        expect(siteDate.siteCalendarLocale().el.datepicker.month8).toBe('August');
    });

    it('is set when the app module loads, before anything renders', async () => {
        window.fluentSupportAdmin = { server_time: '2026-01-02 12:00:00', date_i18n: german };
        vi.resetModules();
        const { default: FluentFramework } = await import('@/admin/Bits/FluentFramework');
        expect(FluentFramework.prototype.humanDiffTime('2026-01-02 10:00:00')).toBe('vor 2 Stunden');
    });

    it('changes nothing on an English site but the pickers\' week start', () => {
        for (const locale of ['en_US', 'en_GB', 'en']) {
            for (const day of [0, 1, 6]) {
                boot({ ...german, locale, start_of_week: day });
                const picker = siteDate.siteCalendarLocale();
                expect(picker.name).toBe(siteDate.PICKER_LOCALE);
                expect(picker.el.datepicker.weeks).toEqual(en.el.datepicker.weeks);
                expect(dayjs('2026-08-05').locale(picker.name).startOf('week').day()).toBe(day);
            }
            boot({ ...german, locale, start_of_week: 0 });
            expect(dayjs('2026-08-03').format('MMMM dddd')).toBe('August Monday');
            expect(ago(40, 'second')).toBe('a few seconds ago');
            expect(ago(-2, 'hour')).toBe('in 2 hours');
            expect(dayjs('2026-08-03 15:11').format('h:mm A a')).toBe('3:11 PM pm');
            expect(weekStart()).toBe('2026-08-03');
        }
    });

    it('keeps report weeks on Monday; only pickers follow "Week Starts On"', async () => {
        const { shortcuts } = await import('@/admin/Modules/Reports/Utils/dateShortCuts');
        const thisWeek = shortcuts.find(shortcut => /this week/i.test(shortcut.text));

        for (const day of [0, 1, 6]) {
            boot({ ...german, start_of_week: day });
            expect(weekStart()).toBe('2026-08-03');
            expect(dayjs(thisWeek.value()[0]).day()).toBe(1);
            expect(dayjs('2026-08-05').locale(siteDate.siteCalendarLocale().name).startOf('week').day()).toBe(day);
        }
    });

    it('keeps English relative times when there is no translation', () => {
        for (const relative of [[], undefined]) {
            boot({ ...german, relative });
            expect(ago(5, 'hour')).toBe('5 hours ago');
            expect(dayjs('2026-03-03').format('MMMM')).toBe('März');
        }
    });

    it('keeps en-gb when PHP sent no, or incomplete, locale data', () => {
        for (const data of [undefined, { locale: 'de_DE', months: [] }]) {
            boot(data);
            expect(dayjs('2026-03-03').format('MMMM dddd')).toBe('March Tuesday');
            expect(siteDate.siteCalendarLocale()).toBeNull();
        }
    });

    it('gives pickers the WordPress names under the picker locale', () => {
        boot(german);
        const { name, el } = siteDate.siteCalendarLocale();

        // English AM/PM: code that reads its own time text back uses this locale.
        expect(dayjs('2026-08-03 15:11').locale(name).format('dddd h:mm A')).toBe('Montag 3:11 PM');
        expect([el.datepicker.now, el.datepicker.clear, el.datepicker.startDate]).toEqual(['Jetzt', 'Leeren', 'Start Date']);
        expect(el.datepicker.weeks.sun).toBe('So.');
        expect(el.datepicker.weeksFull.sat).toBe('Samstag');
        expect(el.datepicker.months.mar).toBe('März');
        expect(el.datepicker.month12).toBe('Dezember');
    });
});

describe('code that depends on date text', () => {
    const files = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap(entry => {
        const full = path.join(dir, entry.name);
        return entry.isDirectory() ? files(full) : (/\.(vue|js)$/.test(full) ? [full] : []);
    });
    const root = path.resolve(import.meta.dirname, '../../../resources');

    it('reads AM/PM back only in the schedule form, which formats with the picker locale', () => {
        const readers = files(path.join(root, 'admin')).concat(files(path.join(root, 'common')))
            .filter(file => /AM\|PM|am\|pm/.test(fs.readFileSync(file, 'utf8'))).map(file => path.basename(file));
        expect(readers).toEqual(['_ScheduleSendMenu.vue']);
    });

    it('sends Element Plus its own English picker text', () => {
        const php = fs.readFileSync(path.resolve(root, '../app/Services/DateTime/DateStrings.php'), 'utf8');
        const sent = Object.fromEntries([...php.matchAll(/'(\w+)'\s+=> __\('([^']+)', 'fluent-support'\)/g)].map(m => [m[1], m[2]]));
        const english = Object.fromEntries(Object.entries(en.el.datepicker).filter(([key, text]) => typeof text === 'string' && text && !/^month\d/.test(key)));
        expect(sent).toEqual(english);
    });
});
