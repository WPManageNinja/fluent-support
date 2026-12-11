<?php
/**
 * The portal block builds a [fluent_support_portal] string from its attributes. A shortcode
 * attribute is not an HTML context: esc_attr() leaves ] alone, so a mailbox value holding
 * one used to close the tag and open another. The mailbox is an id, so only the number goes in.
 */

use FluentSupport\App\Hooks\Handlers\BlockEditorHandler;

return function () {

    $render = function ($attributes) {
        $seen = ['probe' => 0, 'portal' => null];

        add_shortcode('fs_probe', function () use (&$seen) {
            $seen['probe']++;
            return 'FS_PROBE_RAN';
        });

        $capture = function ($return, $tag, $atts) use (&$seen) {
            if ($tag === 'fluent_support_portal') {
                $seen['portal'] = (array) $atts;
            }
            return $return;
        };
        add_filter('pre_do_shortcode_tag', $capture, 10, 3);

        // The portal shortcode adds customer_portal_vars filters as it renders and never
        // removes them; left in place they leak this test's mailbox into later suites.
        $varsHook = 'fluent_support/customer_portal_vars';
        $savedVars = isset($GLOBALS['wp_filter'][$varsHook]) ? clone $GLOBALS['wp_filter'][$varsHook] : null;

        try {
            $seen['html'] = (new BlockEditorHandler())->renderBlock($attributes);
        } finally {
            if ($savedVars === null) {
                unset($GLOBALS['wp_filter'][$varsHook]);
            } else {
                $GLOBALS['wp_filter'][$varsHook] = $savedVars;
            }
            remove_filter('pre_do_shortcode_tag', $capture, 10);
            remove_shortcode('fs_probe');
        }

        return $seen;
    };

    FsTest::case('portal block: a mailbox value cannot open a shortcode of its own', function () use ($render) {
        $seen = $render(['selectedMailbox' => "1'][fs_probe]"]);

        FsTest::assertSame(0, $seen['probe'], 'the injected shortcode never runs');
        FsTest::assert(strpos($seen['html'], 'FS_PROBE_RAN') === false, 'no probe output in the block');
        FsTest::assertSame('1', $seen['portal']['business_box_id'] ?? null, 'only the numeric id reaches the portal');
    });

    FsTest::case('portal block: a numeric mailbox still reaches the portal shortcode', function () use ($render) {
        $seen = $render(['selectedMailbox' => 7, 'showLogoutButton' => true]);

        FsTest::assertSame('7', $seen['portal']['business_box_id'] ?? null, 'mailbox id');
        FsTest::assertSame('yes', $seen['portal']['show_logout'] ?? null, 'logout flag');
    });

    FsTest::case('portal block: no mailbox adds no mailbox attribute', function () use ($render) {
        $seen = $render(['selectedMailbox' => 'not-a-number']);

        FsTest::assert(is_array($seen['portal']), 'the portal shortcode ran');
        FsTest::assert(!isset($seen['portal']['business_box_id']), 'no business_box_id for a non-numeric value');
    });
};
