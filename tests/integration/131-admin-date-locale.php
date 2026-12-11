<?php
/**
 * DateStrings: what the admin app's dates are built from. Relative times
 * are the plugin's translation, else WordPress core's, else empty; never half of one.
 */

use FluentSupport\App\Services\Helper;
use FluentSupport\App\Services\DateTime\DateStrings;
use FluentSupport\App\Services\DateTime\DayjsFormatter;

return function () {
    // The cases below read the WordPress dates; one case covers Fluent Support's own.
    $saved = Helper::getOption('global_business_settings', []);
    $choose = function ($source) use ($saved) {
        Helper::updateOption('global_business_settings', ['date_time_format_source' => $source] + (array) $saved);
    };
    $choose('wordpress');
    // Past the per-locale cache, so each case sees its own translations.
    $locale = function () {
        $call = function ($name) {
            $method = new \ReflectionMethod(DateStrings::class, $name);
            $method->setAccessible(true);
            return $method->invoke(null);
        };
        return $call('names') + ['relative' => $call('relativeTimes'), 'datepicker' => $call('datepicker')];
    };
    $with = function (array $plugin, $core, callable $fn) {
        $filter = function ($translation, $text, $domain) use ($core) {
            if ($domain === 'fluent-support') {
                // The language packs translate this one without a context.
                return $text === '%s ago' ? 'pack %s' : $text;
            }
            return $core && $domain === 'default' ? 'core ' . $text : $text;
        };
        $own = function ($translation, $text, $context, $domain) use ($plugin) {
            return $domain === 'fluent-support' && $context === 'relative time' ? ($plugin[$text] ?? $text) : $translation;
        };
        add_filter('gettext', $filter, 99, 3);
        add_filter('gettext_with_context', $own, 99, 4);
        try {
            return $fn();
        } finally {
            remove_filter('gettext', $filter, 99);
            remove_filter('gettext_with_context', $own, 99);
        }
    };
    $texts = ['in %s', '%s ago', 'a few seconds', 'a minute', '%d minutes', 'an hour', '%d hours', 'a day', '%d days', 'a month', '%d months', 'a year', '%d years'];
    $full = array_combine($texts, array_map(function ($text) { return 'own ' . $text; }, $texts));

    FsTest::case('date locale: names, AM/PM and week start come from WordPress', function () use ($locale) {
        $data = $locale();
        FsTest::assertSame([12, 12, 7, 7], [count($data['months']), count($data['monthsShort']), count($data['weekdays']), count($data['weekdaysShort'])], 'names');
        FsTest::assertSame(['am' => 'am', 'pm' => 'pm', 'AM' => 'AM', 'PM' => 'PM'], $data['meridiem'], 'AM/PM');
        FsTest::assertSame([], $data['monthsGenitive'], 'English months do not decline');
        FsTest::assertSame((int) get_option('start_of_week', 1), $data['start_of_week'], 'week start');
        FsTest::assertSame(determine_locale(), $data['locale'], 'locale');
    });

    FsTest::case('date locale: declined months are sent only where WordPress declines them', function () use ($locale) {
        global $wp_locale;
        $on = function ($translation, $text, $context) {
            return $context === 'decline months names: on or off' ? 'on' : $translation;
        };
        add_filter('gettext_with_context', $on, 99, 3);
        try {
            FsTest::assertSame(array_values($wp_locale->month_genitive), $locale()['monthsGenitive'], 'on');
        } finally {
            remove_filter('gettext_with_context', $on, 99);
        }
        FsTest::assertSame([], $locale()['monthsGenitive'], 'off');
    });

    FsTest::case('date locale: the plugin translation wins', function () use ($locale, $with, $full) {
        $relative = $with($full, true, $locale)['relative'];
        FsTest::assertSame(['own %s ago', 'own in %s', 'own %d hours', 13], [$relative['past'], $relative['future'], $relative['hh'], count($relative)], 'own set');
    });

    FsTest::case('date locale: an incomplete plugin translation falls back to core as a whole', function () use ($locale, $with) {
        $relative = $with(['%s ago' => 'vor %s'], true, $locale)['relative'];
        FsTest::assertSame(['core %s ago', 'core %d hours', 14], [$relative['past'], $relative['hh'], count($relative)], 'core set');
    });

    FsTest::case('date locale: one untranslated text is enough to fall back, so phrases never mix languages', function () use ($locale, $with, $full) {
        foreach (array_keys($full) as $missing) {
            $partial = $full;
            unset($partial[$missing]);
            FsTest::assertSame('core %s ago', $with($partial, true, $locale)['relative']['past'], $missing . ': core');
            FsTest::assertSame([], $with($partial, false, $locale)['relative'], $missing . ': English');
        }
    });

    FsTest::case('date locale: a text that equals the English one does not hide a translation', function () use ($locale, $with, $full) {
        // French: "%d minutes".
        $isFrench = function () {
            return 'fr_FR';
        };
        add_filter('pre_determine_locale', $isFrench);
        try {
            $french = $with(['%d minutes' => '%d minutes'] + $full, false, $locale)['relative'];
        } finally {
            remove_filter('pre_determine_locale', $isFrench);
        }
        FsTest::assertSame(['own %s ago', '%d minutes'], [$french['past'] ?? null, $french['mm'] ?? null], 'plugin translation');

        if (in_array('fr_FR', get_available_languages(), true) && version_compare(get_bloginfo('version'), '6.4', '>=')) {
            switch_to_locale('fr_FR');
            try {
                $core = $locale()['relative'];
            } finally {
                restore_previous_locale();
            }
            FsTest::assertSame(['il y a %s', '%d minutes'], [$core['past'] ?? null, $core['mm'] ?? null], 'WordPress core translation');
        }
    });

    FsTest::case('date locale: core seconds carry the count', function () use ($locale, $with) {
        $relative = $with([], true, $locale)['relative'];
        FsTest::assertSame(['core a second', 'core %d seconds'], [$relative['s'], $relative['ss'] ?? null], 'seconds');
    });

    FsTest::case('date locale: no translation anywhere is empty', function () use ($locale, $with) {
        FsTest::assertSame([], $with(['%s ago' => 'vor %s'], false, $locale)['relative'], 'empty');
    });

    FsTest::case('date locale: "%s ago" from the language packs never mixes with English units', function () use ($locale, $with) {
        FsTest::assertSame([], $with([], false, $locale)['relative'], 'no mix');
    });

    FsTest::case('date formats: WordPress formats convert to Day.js', function () {
        $expected = [
            'F j, Y' => 'MMMM D, YYYY', 'Y-m-d' => 'YYYY-MM-DD', 'm/d/Y' => 'MM/DD/YYYY', 'd/m/Y' => 'DD/MM/YYYY',
            'g:i a' => 'h:mm a', 'g:i A' => 'h:mm A', 'H:i' => 'HH:mm', 'G:i:s' => 'H:mm:ss',
            'j. F Y' => 'D. MMMM YYYY', 'd.m.y' => 'DD.MM.YY', 'l, jS F Y' => 'dddd, Do MMMM YYYY', 'D, n/j' => 'ddd, M/D',
            'j \d\e F' => 'D [d][e] MMMM', 'H\hi' => 'HH[h]mm', 'Y年n月j日' => 'YYYY年M月D日',
        ];
        foreach ($expected as $php => $dayjs) {
            FsTest::assertSame($dayjs, DayjsFormatter::convert($php), $php);
        }
        // An escaped accented or Asian letter is several bytes; the format also goes through JSON.
        $escaped = ['l j F Y \à H\hi' => 'dddd D MMMM YYYY [à] HH[h]mm', 'Y\年n\月j\日' => 'YYYY[年]M[月]D[日]', 'j \😀 Y' => 'D [😀] YYYY'];
        foreach ($escaped as $php => $dayjs) {
            FsTest::assertSame($dayjs, json_decode(wp_json_encode(DayjsFormatter::convert($php))), $php);
        }
        FsTest::assertSame('', DayjsFormatter::convert('j ' . "\xC3" . ' Y'), 'broken UTF-8 keeps the app format');

        // Day.js reads touching tokens of one letter as one token.
        foreach (['mF', 'MF', 'jd', 'Dl', 'yY', 'YY', 'gg', 'HG', 'ii', 'djS', 'j F Yy'] as $php) {
            FsTest::assertSame('', DayjsFormatter::convert($php), $php . ' keeps the app format');
        }
        foreach (['Ymd' => 'YYYYMMDD', 'dmY' => 'DDMMYYYY', 'His' => 'HHmmss', 'j\.n' => 'D[.]M', 'm\-n' => 'MM[-]M', 'Aa' => 'Aa', 'iM' => 'mmMMM', 'Dj' => 'dddD'] as $php => $dayjs) {
            FsTest::assertSame($dayjs, DayjsFormatter::convert($php), $php);
        }

        // Tokens Day.js cannot print: some throw (W, T, e), others print something else.
        foreach (['', '  ', 'N', 'z', 'W', 't', 'c', 'U', 'g:i a T', 'j F Y e', 'dS M', 'S', '[Y]', 'Y\\'] as $php) {
            FsTest::assertSame('', DayjsFormatter::convert($php), '"' . $php . '" keeps the app format');
        }
    });

    FsTest::case('date formats: the converted format prints what wp_date() prints', function () {
        // Day.js is not available here, so this prints a format the way Day.js does (its own tokens, the names the app is sent).
        $print = function ($dayjs, DateTimeInterface $at, array $site) {
            $declined = !empty($site['monthsGenitive'])
                && preg_match('/(^|[^D])DD?\.? MMMM(?!\[?[\p{L}\p{N}_])/u', $dayjs);
            $month = (int) $at->format('n') - 1;
            $day = (int) $at->format('j');
            $hour = (int) $at->format('G');
            $ordinal = $day . (in_array($day % 100, [11, 12, 13], true) ? 'th' : ([1 => 'st', 2 => 'nd', 3 => 'rd'][$day % 10] ?? 'th'));
            $values = [
                'YYYY' => $at->format('Y'), 'YY' => $at->format('y'),
                'MMMM' => $declined ? $site['monthsGenitive'][$month] : $site['months'][$month],
                'MMM' => $site['monthsShort'][$month], 'MM' => $at->format('m'), 'M' => $at->format('n'),
                'DD' => $at->format('d'), 'Do' => $ordinal, 'D' => (string) $day,
                'dddd' => $site['weekdays'][(int) $at->format('w')], 'ddd' => $site['weekdaysShort'][(int) $at->format('w')],
                'HH' => $at->format('H'), 'H' => (string) $hour,
                'hh' => $at->format('h'), 'h' => $at->format('g'),
                'mm' => $at->format('i'), 'ss' => $at->format('s'),
                'A' => $site['meridiem'][$hour < 12 ? 'AM' : 'PM'], 'a' => $site['meridiem'][$hour < 12 ? 'am' : 'pm'],
            ];
            return preg_replace_callback('/\[([^\]]+)\]|YYYY|YY|MMMM|MMM|MM|M|DD|Do|D|dddd|ddd|HH|H|hh|h|mm|ss|A|a/u', function ($match) use ($values) {
                return isset($match[1]) && $match[1] !== '' ? $match[1] : $values[$match[0]];
            }, $dayjs);
        };

        // Formats the converter handles and ones it leaves to the app; the second kind is only checked to fall back.
        $formats = [
            'F j, Y', 'j F Y', 'j. F Y', 'd/m/Y', 'm/d/Y', 'Y-m-d', 'd.m.Y', 'd.m.y', 'M j, Y', 'D, d M Y', 'l, F j, Y', 'l, j. F Y',
            'jS F Y', 'F jS, Y', 'j \d\e F \d\e Y', '\T\o\d\a\y: F j', 'Y年n月j日', 'Y年n月j日(D)', 'n/j/y', 'F Y',
            'g:i a', 'g:i A', 'H:i', 'G:i:s', 'h:i:s A', 'F j, Y g:i a', 'j. F Y H:i', 'l, H\hi',
        ];
        $unconverted = ['W', 'U', 'c', 'mF', 'g:i a T', 'l jS \of F Y'];
        $instants = ['2026-03-04 15:07:09', '2026-11-30 00:05:01', '2026-01-01 12:00:00', '2026-12-22 09:30:45'];
        $date = get_option('date_format');
        $compared = 0;

        try {
            foreach (['en_US', 'de_DE', 'ru_RU'] as $language) {
                if ($language !== 'en_US') {
                    FsTest::assert(in_array($language, get_available_languages(), true), $language . ' language pack is installed (lab setup installs it)');
                    switch_to_locale($language);
                }
                try {
                    $site = DateStrings::all();
                    foreach (array_merge($formats, $unconverted) as $format) {
                        update_option('date_format', $format);
                        $dayjs = DayjsFormatter::formats()['date'];
                        if (in_array($format, $unconverted, true)) {
                            FsTest::assertSame('', $dayjs, $language . ' ' . $format . ' falls back');
                            continue;
                        }
                        FsTest::assert($dayjs !== '', $language . ' ' . $format . ' converts');
                        foreach ($instants as $instant) {
                            $at = new DateTimeImmutable($instant, wp_timezone());
                            FsTest::assertSame(
                                wp_date($format, $at->getTimestamp()),
                                $print($dayjs, $at, $site),
                                $language . ' ' . $format . ' at ' . $instant
                            );
                            $compared++;
                        }
                    }
                } finally {
                    if ($language !== 'en_US') {
                        restore_previous_locale();
                    }
                }
            }
        } finally {
            update_option('date_format', $date);
        }
        FsTest::assertSame(count($formats) * count($instants) * 3, $compared, 'every format was compared');
    });

    FsTest::case('date formats: a language that declines months gets the day first, as WordPress prints it', function () {
        $date = get_option('date_format');
        $on = function ($translation, $text, $context) {
            return $context === 'decline months names: on or off' ? 'on' : $translation;
        };
        $expected = ['F j, Y' => 'D MMMM, YYYY', 'F jS, Y' => 'D MMMM, YYYY', 'l, F d' => 'dddd, DD MMMM', 'j F Y' => 'D MMMM YYYY', 'M j, Y' => 'MMM D, YYYY', 'F Y' => 'MMMM YYYY'];
        add_filter('gettext_with_context', $on, 99, 3);
        try {
            foreach ($expected as $format => $dayjs) {
                update_option('date_format', $format);
                FsTest::assertSame($dayjs, DayjsFormatter::formats()['date'], $format);
            }
        } finally {
            remove_filter('gettext_with_context', $on, 99);
            update_option('date_format', $date);
        }
    });

    FsTest::case('date formats: compact formats keep the site order', function () {
        $date = get_option('date_format');
        $expected = [
            'F j, Y'           => ['MMMM D, YYYY', 'MMM D, YYYY', 'MMM D'],
            'j. F Y'           => ['D. MMMM YYYY', 'D. MMM YYYY', 'D. MMM'],
            'l, j. F Y'        => ['dddd, D. MMMM YYYY', 'D. MMM YYYY', 'D. MMM'],
            'd/m/Y'            => ['DD/MM/YYYY', 'DD/MM/YYYY', 'DD/MM'],
            'Y-m-d'            => ['YYYY-MM-DD', 'YYYY-MM-DD', 'MM-DD'],
            'jS F Y'           => ['Do MMMM YYYY', 'Do MMM YYYY', 'Do MMM'],
            'j \d\e F \d\e Y'  => ['D [d][e] MMMM [d][e] YYYY', 'D [d][e] MMM [d][e] YYYY', 'D [d][e] MMM'],
            'Y年n月j日'         => ['YYYY年M月D日', 'YYYY年M月D日', 'M月D日'],
            'Y年n月j日(D)'      => ['YYYY年M月D日(ddd)', 'YYYY年M月D日', 'M月D日'],
            'Y년 n월 j일 (l)'    => ['YYYY년 M월 D일 (dddd)', 'YYYY년 M월 D일', 'M월 D일'],
            'Y年n月j日（D）'     => ['YYYY年M月D日（ddd）', 'YYYY年M月D日', 'M月D日'],
            'l jS \of F Y'     => ['', '', ''],
            'l jS \o\f F Y'    => ['dddd Do [o][f] MMMM YYYY', 'Do [o][f] MMM YYYY', 'Do [o][f] MMM'],
            'j. F, Y.'         => ['D. MMMM, YYYY.', 'D. MMM, YYYY.', 'D. MMM'],
            'Y, j F'           => ['YYYY, D MMMM', 'YYYY, D MMM', 'D MMM'],
            'j. n. Y'          => ['D. M. YYYY', 'D. M. YYYY', 'D. M'],
            // A weekday or year at the end takes its separator, not the date's suffix.
            'Y年n月j日 l'       => ['YYYY年M月D日 dddd', 'YYYY年M月D日', 'M月D日'],
            'Y年n月j日l'        => ['YYYY年M月D日dddd', 'YYYY年M月D日', 'M月D日'],
            'Y\年n\月j\日 l'    => ['YYYY[年]M[月]D[日] dddd', 'YYYY[年]M[月]D[日]', 'M[月]D[日]'],
            'Y년 n월 j일 l'      => ['YYYY년 M월 D일 dddd', 'YYYY년 M월 D일', 'M월 D일'],
            'n月j日 Y年'        => ['M月D日 YYYY年', 'M月D日 YYYY年', 'M月D日'],
            'j. F Y. l'        => ['D. MMMM YYYY. dddd', 'D. MMM YYYY.', 'D. MMM'],
            'd/m/Y D'          => ['DD/MM/YYYY ddd', 'DD/MM/YYYY', 'DD/MM'],
            'l d/m/Y'          => ['dddd DD/MM/YYYY', 'DD/MM/YYYY', 'DD/MM'],
            // A word before the year, and text the format starts with right before it, go with the year.
            '\n\g\à\y j \t\h\á\n\g n \n\ă\m Y' => ['[n][g][à][y] D [t][h][á][n][g] M [n][ă][m] YYYY', '[n][g][à][y] D [t][h][á][n][g] M [n][ă][m] YYYY', '[n][g][à][y] D [t][h][á][n][g] M'],
            'j F \n\ă\m Y, l'  => ['D MMMM [n][ă][m] YYYY, dddd', 'D MMM [n][ă][m] YYYY', 'D MMM'],
            'j F \г. Y'        => ['D MMMM [г]. YYYY', 'D MMM [г]. YYYY', 'D MMM'],
            '民國Y年n月j日'      => ['民國YYYY年M月D日', '民國YYYY年M月D日', 'M月D日'],
            'l 民國Y年n月j日'    => ['dddd 民國YYYY年M月D日', '民國YYYY年M月D日', 'M月D日'],
            '\D\e\n j. F Y'    => ['[D][e][n] D. MMMM YYYY', '[D][e][n] D. MMM YYYY', '[D][e][n] D. MMM'],
            'n月j日 民國Y年'     => ['M月D日 民國YYYY年', 'M月D日 民國YYYY年', 'M月D日'],
            'j F (Y)'          => ['D MMMM (YYYY)', 'D MMM (YYYY)', 'D MMM'],
            'd.m.Y'            => ['DD.MM.YYYY', 'DD.MM.YYYY', 'DD.MM'],
            // No compact formats where the full one keeps the app's own, or without a day.
            'F j, Y N'         => ['', '', ''],
            'N, F j'           => ['', '', ''],
            'j F o'            => ['', '', ''],
            'F Y'              => ['MMMM YYYY', '', ''],
            'l'                => ['dddd', '', ''],
            '\j F Y'           => ['[j] MMMM YYYY', '', ''],
            'j F Y, l'         => ['D MMMM YYYY, dddd', 'D MMM YYYY', 'D MMM'],
            'D, M j'           => ['ddd, MMM D', 'MMM D', 'MMM D'],
            'Y'                => ['YYYY', '', ''],
            'z'                => ['', '', ''],
        ];
        try {
            foreach ($expected as $format => $formats) {
                update_option('date_format', $format);
                $all = DayjsFormatter::formats();
                FsTest::assertSame($formats, [$all['date'], $all['date_medium'], $all['date_short']], $format);
            }
            FsTest::assertSame('', $all['date_time'], 'no half a date and time');
        } finally {
            update_option('date_format', $date);
        }
    });

    FsTest::case('date strings: the keys and the filter', function () {
        FsTest::assertSame(['locale', 'start_of_week', 'months', 'monthsShort', 'weekdays', 'weekdaysShort', 'monthsGenitive', 'meridiem', 'relative', 'datepicker', 'formats'], array_keys(DateStrings::all()), 'keys');
        $filter = function ($strings) {
            return ['locale' => 'en_US'] + $strings;
        };
        add_filter('fluent_support/date_time_strings', $filter);
        try {
            FsTest::assertSame('en_US', DateStrings::all()['locale'], 'filtered');
        } finally {
            remove_filter('fluent_support/date_time_strings', $filter);
        }
    });

    FsTest::case('date strings: a site that never chose WordPress keeps the app\'s English dates', function () use ($choose, $saved) {
        try {
            foreach ([null, 'fluent_support', 'x'] as $source) {
                Helper::updateOption('global_business_settings', array_diff_key((array) $saved, ['date_time_format_source' => 1]) + ($source === null ? [] : ['date_time_format_source' => $source]));
                FsTest::assertSame(['locale' => 'en_US', 'formats' => []], DateStrings::all(), (string) $source);
            }
        } finally {
            $choose('wordpress');
        }
    });

    FsTest::case('date strings: each locale has its own', function () {
        if (!in_array('de_DE', get_available_languages(), true)) {
            FsTest::skip('de_DE is not installed');
            return;
        }
        DateStrings::all();
        switch_to_locale('de_DE');
        try {
            FsTest::assertSame(['de_DE', 'März'], [DateStrings::all()['locale'], DateStrings::all()['months'][2]], 'not the cached English');
        } finally {
            restore_previous_locale();
        }
    });

    Helper::updateOption('global_business_settings', $saved);
};
