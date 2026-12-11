<?php
/**
 * Customer portal dates: "3 hours ago" as the plugin's own "%s ago" around WordPress's
 * human_time_diff(), and the close date in the site's WordPress date and time format.
 */

use FluentSupport\App\Models\Ticket;
use FluentSupport\App\Modules\PermissionManager;
use FluentSupport\App\Services\Helper;

return function () {

    $marker = FsFactory::marker();
    $adminId = get_current_user_id();

    $becomeUser = function ($userId) {
        wp_set_current_user($userId);
        PermissionManager::currentUserPermissions(false);
    };

    /**
     * Run $fn with translations: $core for WordPress core's "%s ago" and hours,
     * $plugin for the plugin's "%s ago". null leaves that one untranslated.
     */
    $translated = function ($core, $plugin, callable $fn) {
        $gettext = function ($translation, $text, $domain) use ($core, $plugin) {
            if ($text !== '%s ago') {
                return $translation;
            }
            if ($domain === 'default' && $core) {
                return $core;
            }
            return $domain === 'fluent-support' && $plugin ? $plugin : $translation;
        };
        $plural = function ($translation, $single, $plural, $number, $domain) use ($core) {
            return $core && $domain === 'default' && $single === '%s hour' ? ($number == 1 ? '%s Stunde' : '%s Stunden') : $translation;
        };
        add_filter('gettext', $gettext, 99, 3);
        add_filter('ngettext', $plural, 99, 5);
        try {
            return $fn();
        } finally {
            remove_filter('gettext', $gettext, 99);
            remove_filter('ngettext', $plural, 99);
        }
    };

    $login = substr($marker . '-portal-dates', 0, 60);
    $userId = wp_insert_user([
        'user_login' => $login,
        'user_email' => $marker . '-portal-dates@example.invalid',
        'user_pass'  => wp_generate_password(20),
        'role'       => 'subscriber',
    ]);
    if (is_wp_error($userId)) {
        throw new RuntimeException('Could not create portal WP user: ' . $userId->get_error_message());
    }

    try {
        $customer = FsFactory::customer([
            'email'   => $marker . '-portal-dates@example.invalid',
            'user_id' => $userId,
        ]);
        $ticket = FsFactory::ticket(['customer_id' => $customer->id, 'privacy' => 'private']);
        // Two hours before now, in site time like every stored date.
        Ticket::where('id', $ticket->id)->update(['created_at' => wp_date('Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS - 60)]);
        $serial = (int) Ticket::find($ticket->id)->serial_number;

        $humanDates = function () use ($becomeUser, $userId, $serial, $adminId) {
            $becomeUser($userId);
            try {
                $list = FsTest::rest('GET', '/customer-portal/tickets');
                $view = FsTest::rest('GET', '/customer-portal/tickets/' . $serial);
            } finally {
                $becomeUser($adminId);
            }
            FsTest::assertHealthy($list, 'GET /customer-portal/tickets');
            FsTest::assertHealthy($view, 'GET /customer-portal/tickets/{serial}');
            // The list is a paginator object; read it as the client does.
            $rows = json_decode(wp_json_encode($list['data']), true)['tickets']['data'] ?? [];
            $row = array_values(array_filter($rows, function ($row) use ($serial) {
                return (int) $row['serial_number'] === $serial;
            }));
            return [$row[0]['human_date'] ?? null, $view['data']['ticket']['human_date'] ?? null];
        };

        FsTest::case('portal dates: "ago" is the plugin\'s own translation around WordPress\'s duration', function () use ($translated, $humanDates) {
            // Core's "%s ago" is translated too, so this proves the plugin's is the one used.
            $dates = $translated('core %s', 'vor %s', $humanDates);
            FsTest::assertSame(['vor 2 Stunden', 'vor 2 Stunden'], $dates, 'list and ticket');
        });

        FsTest::case('portal dates: English without translations', function () use ($translated, $humanDates) {
            $dates = $translated(null, null, $humanDates);
            FsTest::assertSame(['2 hours ago', '2 hours ago'], $dates, 'list and ticket');
        });

        FsTest::case('portal dates: a future date reads "in"', function () {
            $in = \FluentSupport\App\Services\DateTime\DateStrings::timeAgo(wp_date('Y-m-d H:i:s', time() + 2 * HOUR_IN_SECONDS + 60));
            FsTest::assertSame('in 2 hours', $in, 'future');
        });

        FsTest::case('portal dates: the close date uses the WordPress date and time format', function () use ($becomeUser, $userId, $serial, $ticket, $adminId) {
            $format = function ($name) {
                return function () use ($name) {
                    return $name === 'date_format' ? 'j. F Y' : 'H:i';
                };
            };
            $saved = Helper::getOption('global_business_settings', []);
            Helper::updateOption('global_business_settings', ['date_time_format_source' => 'wordpress'] + (array) $saved);
            add_filter('pre_option_date_format', $format('date_format'));
            add_filter('pre_option_time_format', $format('time_format'));
            $becomeUser($userId);
            try {
                $closed = FsTest::rest('POST', '/customer-portal/tickets/' . $serial . '/close');
                Ticket::where('id', $ticket->id)->update(['resolved_at' => '2026-03-04 15:07:00']);
                $view = FsTest::rest('GET', '/customer-portal/tickets/' . $serial);
            } finally {
                $becomeUser($adminId);
                remove_all_filters('pre_option_date_format');
                remove_all_filters('pre_option_time_format');
                Helper::updateOption('global_business_settings', $saved);
            }
            FsTest::assertHealthy($closed, 'POST /customer-portal/tickets/{serial}/close');
            $resolvedAt = (string) Ticket::find($ticket->id)->getOriginal('resolved_at');
            FsTest::assertSame(
                mysql2date('j. F Y H:i', $closed['data']['ticket']['resolved_at'] ?? ''),
                $closed['data']['ticket']['resolved_date'] ?? null,
                'close response'
            );
            FsTest::assertSame('2026-03-04 15:07:00', $resolvedAt, 'resolved_at is stored as before');
            FsTest::assertSame(
                ['2026-03-04 15:07:00', '4. March 2026 15:07'],
                [$view['data']['ticket']['resolved_at'] ?? null, $view['data']['ticket']['resolved_date'] ?? null],
                'ticket view: raw resolved_at stays, resolved_date is formatted'
            );
        });
    } finally {
        $becomeUser($adminId);
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($userId);
    }
};
