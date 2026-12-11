<?php
/**
 * Helper::hitRateLimit() without a persistent object cache: parallel requests
 * are counted once each, so a limit of N lets exactly N of them through.
 *
 * The parallel requests are separate `wp eval` processes released at the same
 * instant, since one PHP process can't race itself.
 */

use FluentSupport\App\Services\Helper;

return function () {

    $wpdb_clean = function () {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'fs\\_rl\\_%'");
    };

    FsTest::case('hitRateLimit: sequential calls trip after the limit', function () use ($wpdb_clean) {
        $key = 'fstest_rl_seq_' . wp_generate_password(8, false);
        $results = [];
        for ($i = 0; $i < 5; $i++) {
            $results[] = Helper::hitRateLimit($key, 3);
        }
        $wpdb_clean();
        FsTest::assertSame([false, false, false, true, true], $results, 'limit of 3');
    });

    FsTest::case('hitRateLimit: hits count for exactly the last window, wherever the edge falls', function () use ($wpdb_clean) {
        global $wpdb;
        $seed = function ($key, $age, $count) use ($wpdb) {
            for ($i = 0; $i < $count; $i++) {
                $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')", 'fs_rl_' . md5($key) . '_seed' . $i . '_' . (time() - $age)));
            }
        };

        // 5 hits 14 minutes ago, 4 more now: the 6th hit in 15 minutes is the next one.
        $recent = 'fstest_rl_win_a_' . wp_generate_password(8, false);
        $seed($recent, 14 * 60, 5);
        $recentResults = [Helper::hitRateLimit($recent, 5)];

        // 5 hits 16 minutes ago: outside the window, so five new hits are allowed and the sixth is not.
        $old = 'fstest_rl_win_b_' . wp_generate_password(8, false);
        $seed($old, 16 * 60, 5);
        $oldResults = [];
        for ($i = 0; $i < 6; $i++) {
            $oldResults[] = Helper::hitRateLimit($old, 5);
        }

        $wpdb_clean();
        FsTest::assertSame([true], $recentResults, 'five hits from 14 minutes ago leave no room');
        FsTest::assertSame([false, false, false, false, false, true], $oldResults, 'hits from 16 minutes ago no longer count');
    });

    FsTest::case('hitRateLimit: fails closed when the counter cannot be updated', function () use ($wpdb_clean) {
        $key = 'fstest_rl_fail_' . wp_generate_password(8, false);
        // The hit's INSERT writes nothing, as when the options table rejects it.
        $break = function ($sql) {
            return (stripos($sql, 'INSERT INTO') === 0 && strpos($sql, 'fs_rl_') !== false) ? 'SELECT 1 FROM DUAL WHERE 1 = 0' : $sql;
        };
        add_filter('query', $break);
        try {
            $blocked = Helper::hitRateLimit($key, 1000);
        } finally {
            remove_filter('query', $break);
        }
        $wpdb_clean();
        FsTest::assertSame(true, $blocked, 'blocked although the count is far below the limit');
        FsTest::assertSame(false, Helper::hitRateLimit($key, 1000), 'allowed again once updates work');
        $wpdb_clean();
    });

    FsTest::case('hitRateLimit: old counter rows are cleaned up, current ones are kept', function () use ($wpdb_clean) {
        global $wpdb;
        $old = 'fs_rl_' . md5('fstest_old') . '_abc_' . (time() - 3600);
        $future = 'fs_rl_' . md5('fstest_future') . '_abc_' . (time() + 3600);
        foreach ([$old, $future] as $name) {
            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')", $name));
        }
        $key = 'fstest_rl_clean_' . wp_generate_password(8, false);
        // Cleanup runs on about 1 call in 50.
        for ($i = 0; $i < 1500; $i++) {
            Helper::hitRateLimit($key, 100000);
            if (!$wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->options} WHERE option_name = %s", $old))) {
                break;
            }
        }
        $oldLeft = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->options} WHERE option_name = %s", $old));
        $futureLeft = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->options} WHERE option_name = %s", $future));
        $wpdb_clean();
        FsTest::assertSame(null, $oldLeft, 'the expired counter row is deleted');
        FsTest::assertSame('1', (string) $futureLeft, 'a current counter row is kept');
    });

    FsTest::case('hitRateLimit: 30 parallel requests against a limit of 10 never let more than 10 through', function () use ($wpdb_clean) {
        $key = 'fstest_rl_par_' . wp_generate_password(8, false);
        $start = microtime(true) + 6;
        $code = '$s=' . $start . ';while(microtime(true)<$s){usleep(500);}'
            . 'echo "R=" . (\FluentSupport\App\Services\Helper::hitRateLimit("' . $key . '", 10) ? "blocked" : "allowed");';

        $procs = [];
        for ($i = 0; $i < 30; $i++) {
            $cmd = escapeshellarg(PHP_BINARY) . ' /usr/local/bin/wp --allow-root --path=' . escapeshellarg(ABSPATH)
                . ' eval ' . escapeshellarg($code);
            $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $pipesAll[] = $pipes;
        }

        $allowed = 0;
        $blocked = 0;
        foreach ($pipesAll as $i => $pipes) {
            $out = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($procs[$i]);
            if (strpos($out, 'R=allowed') !== false) {
                $allowed++;
            } elseif (strpos($out, 'R=blocked') !== false) {
                $blocked++;
            }
        }
        $wpdb_clean();

        FsTest::assertSame(30, $allowed + $blocked, 'all 30 processes answered (allowed ' . $allowed . ', blocked ' . $blocked . ')');
        // A simultaneous burst may refuse every request (each sees the others' rows), but never lets extra through.
        FsTest::assert($allowed <= 10, 'requests let through a limit of 10: ' . $allowed);
    });
};
