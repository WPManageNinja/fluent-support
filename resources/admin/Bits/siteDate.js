import dayjs from 'dayjs';
import updateLocale from 'dayjs/plugin/updateLocale';
import 'dayjs/locale/en-gb';
import en from 'element-plus/es/locale/lang/en';

dayjs.extend(updateLocale);

/** Pickers, and code that reads its own time text back: AM/PM here stays English. */
export const PICKER_LOCALE = 'fs-site-picker';

// The PHP data (DateStrings::all()), or null when the site keeps the app's own dates.
function siteData() {
    const site = window.fluentSupportAdmin?.date_i18n;
    const complete = site && site.months?.length === 12 && site.monthsShort?.length === 12
        && site.weekdays?.length === 7 && site.weekdaysShort?.length === 7;
    return complete ? site : null;
}

const isEnglish = (site) => /^en(_|$)/i.test(site.locale);

// The data of a non-English site: English keeps the dates it always had, apart from the pickers' week start.
function siteDate() {
    const site = siteData();
    return site && !isEnglish(site) ? site : null;
}

// Only pickers follow "Week Starts On"; report ranges keep their Monday start.
function pickerLocale(site) {
    dayjs.locale({ ...dayjs.Ls['en-gb'], name: PICKER_LOCALE, weekStart: site.start_of_week, meridiem: undefined }, null, true);
}

// Day.js uses 's' for 0-44 seconds; WordPress's is "a second", with a counted text beside it.
function relativeTimes(site, english) {
    if (!site.relative?.past) {
        return english;
    }
    // Day.js fills only "%s" around a phrase and "%d" inside it; some translations use the other one.
    const texts = Object.fromEntries(Object.entries(site.relative).map(([unit, text]) => [
        unit, text.replace(/%(?:1\$)?[sd]/, unit === 'past' || unit === 'future' ? '%s' : '%d')
    ]));
    const { ss, ...units } = texts;
    if (ss) {
        units.s = (count) => (count > 1 ? ss : texts.s).replace('%d', count);
    }
    return { ...english, ...units };
}

// Day.js throws on an empty name, so a hole takes the English one.
function names(translated, english) {
    return english.map((name, index) => translated[index] || name);
}

// WordPress declines the month in "j F" and "j. F" in some languages ("2 ноября"), unless letters are attached.
function monthNames(months, genitive) {
    if (genitive.length !== 12) {
        return months;
    }
    const pick = (date, format) => (/(^|[^D])DD?\.? MMMM(?!\[?[\p{L}\p{N}_])/u.test(format) && genitive[date.month()]) || months[date.month()];
    // The lists Day.js plugins read when months is a function.
    pick.s = months;
    pick.f = genitive;
    return pick;
}

/** Follow the agent's WordPress language; English sites keep the dates they always had. */
export function configureSiteDateLocale() {
    dayjs.locale('en-gb');

    const data = siteData();
    if (data && isEnglish(data)) {
        pickerLocale(data);
        return;
    }

    const site = siteDate();
    if (!site) {
        return;
    }

    const english = dayjs.Ls['en-gb'];
    const weekdaysShort = names(site.weekdaysShort, english.weekdaysShort);

    dayjs.updateLocale('en-gb', {
        months: monthNames(names(site.months, english.months), site.monthsGenitive || []),
        monthsShort: names(site.monthsShort, english.monthsShort),
        weekdays: names(site.weekdays, english.weekdays),
        weekdaysShort,
        weekdaysMin: weekdaysShort,
        relativeTime: relativeTimes(site, english.relativeTime),
        meridiem: (hour, minute, lowercase) => {
            const key = hour < 12 ? 'am' : 'pm';
            const cased = lowercase ? key : key.toUpperCase();
            return site.meridiem?.[cased] || cased;
        }
    });

    pickerLocale(site);
}

/** Element Plus locale: WordPress month and weekday names in date pickers; English names with the site's week start for English. */
export function siteCalendarLocale() {
    const data = siteData();
    if (data && isEnglish(data)) {
        return { ...en, name: PICKER_LOCALE };
    }

    const site = siteDate();
    if (!site) {
        return null;
    }

    const weekKeys = Object.keys(en.el.datepicker.weeks);
    const monthKeys = Object.keys(en.el.datepicker.months);

    return {
        ...en,
        // Pickers format with dayjs().locale(name), so this must be the picker locale above.
        name: PICKER_LOCALE,
        el: {
            ...en.el,
            datepicker: {
                ...en.el.datepicker,
                ...site.datepicker,
                weeks: Object.fromEntries(weekKeys.map((key, index) => [key, site.weekdaysShort[index] || en.el.datepicker.weeks[key]])),
                weeksFull: Object.fromEntries(weekKeys.map((key, index) => [key, site.weekdays[index] || en.el.datepicker.weeksFull[key]])),
                months: Object.fromEntries(monthKeys.map((key, index) => [key, site.monthsShort[index] || en.el.datepicker.months[key]])),
                ...Object.fromEntries(site.months.map((month, index) => [`month${index + 1}`, month || en.el.datepicker[`month${index + 1}`]]))
            }
        }
    };
}
