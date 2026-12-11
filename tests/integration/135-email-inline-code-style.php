<?php
/**
 * Inline code in a ticket email.
 *
 * The email CSS is inlined by Emogrifier, so every mail client applies it. `pre, code`
 * shared one rule with 1.5em padding: a single inline `[shortcode]` inside a sentence
 * became a block-sized grey box in the customer's inbox. Inline code gets a small
 * padding; only a `pre` block keeps the large one, and code inside a `pre` adds none.
 */

use FluentSupport\App\Hooks\Handlers\EmailNotificationHandler;

return function () {

    $render = function ($bodyHtml) {
        $handler = new EmailNotificationHandler();
        $method = new ReflectionMethod($handler, 'parseEmailBody');
        $method->setAccessible(true);

        $business = new stdClass();
        $business->name = 'Test Desk';
        $business->email_footer = null;

        return $method->invoke($handler, $bodyHtml, [
            'email_type' => 'ticket_replied_by_agent_email_to_customer',
            'business'   => $business,
        ]);
    };

    // The inline declarations Emogrifier wrote on the first element matching $xpath.
    $styleOf = function ($html, $xpath) {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        $node = (new DOMXPath($dom))->query($xpath)->item(0);
        if (!$node) {
            return null;
        }
        $rules = [];
        foreach (explode(';', $node->getAttribute('style')) as $declaration) {
            if (strpos($declaration, ':') === false) {
                continue;
            }
            list($property, $value) = explode(':', $declaration, 2);
            $rules[strtolower(trim($property))] = trim($value);
        }
        return $rules;
    };

    $html = $render(
        '<p>Use the page containing <code id="inline">[fluent_cart_checkout]</code> instead.</p>'
        . '<pre id="block"><code id="nested">add_filter(\'x\', \'__return_true\');</code></pre>'
    );

    FsTest::case('inline code in a sentence has a small padding, not the block padding', function () use ($html, $styleOf) {
        $inline = $styleOf($html, '//code[@id="inline"]');
        FsTest::assert(is_array($inline), 'inline <code> is in the rendered email');
        FsTest::assertSame('2px 6px', $inline['padding'] ?? null, 'inline code padding');
        FsTest::assertSame('#e1ebee', $inline['background'] ?? null, 'inline code keeps its tint');
        FsTest::assertSame('3px', $inline['border-radius'] ?? null, 'inline code corners');
    });

    FsTest::case('a pre block keeps the large padding and wraps long lines', function () use ($html, $styleOf) {
        $block = $styleOf($html, '//pre[@id="block"]');
        FsTest::assert(is_array($block), '<pre> is in the rendered email');
        FsTest::assertSame('1.5em', $block['padding'] ?? null, 'pre padding');
        FsTest::assertSame('pre-wrap', $block['white-space'] ?? null, 'pre wraps');
        FsTest::assertSame('#e1ebee', $block['background'] ?? null, 'pre tint');
    });

    FsTest::case('code inside a pre adds no second padding or tint', function () use ($html, $styleOf) {
        $nested = $styleOf($html, '//pre[@id="block"]/code');
        FsTest::assert(is_array($nested), 'nested <code> is in the rendered email');
        FsTest::assertSame('0', $nested['padding'] ?? null, 'nested code padding');
        FsTest::assertSame('none', $nested['background'] ?? null, 'nested code background');
    });
};
