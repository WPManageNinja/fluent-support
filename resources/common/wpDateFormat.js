import dayjs from 'dayjs';
import advancedFormat from 'dayjs/plugin/advancedFormat';

// "jS" in a WordPress format becomes "Do".
dayjs.extend(advancedFormat);

const KEYS = { date: 'date', medium: 'date_medium', short: 'date_short', time: 'time', datetime: 'date_time' };

/**
 * The site's format (Day.js, from DayjsFormatter) while "Date and Time Format" is WordPress;
 * otherwise, or where it cannot be converted, the caller's own format.
 *
 * @param {'date'|'medium'|'short'|'time'|'datetime'} kind
 * @param {string} fallback Day.js format
 */
export function siteFormat(kind, fallback) {
    return window.fluentSupportAdmin?.date_i18n?.formats?.[KEYS[kind]] || fallback;
}
