import dayjs from 'dayjs';
import utc from 'dayjs/plugin/utc';
import { siteFormat } from './wpDateFormat';

dayjs.extend(utc);

/**
 * A unix timestamp in UTC, e.g. "Wed, Oct 28 · 9:00 AM UTC" or, short, "Wed 9:00 AM UTC".
 *
 * @param {number} timestamp Unix seconds
 * @param {boolean} short
 * @return {string} '' when there is no timestamp
 */
export function formatUtcTime(timestamp, short = false) {
    if (!timestamp) {
        return '';
    }

    return dayjs.unix(timestamp).utc().format((short ? 'ddd ' : `ddd, ${siteFormat('short', 'MMM D')} · `) + siteFormat('time', 'h:mm A')) + ' UTC';
}
