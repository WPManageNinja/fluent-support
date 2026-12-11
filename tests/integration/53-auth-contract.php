<?php
/**
 * The portal's own auth endpoints (signup, login, two_fa, reset_pass): status,
 * response keys and message of every branch. The login script
 * (resources/customer_portal/login_helper.js) reads these.
 *
 * Recorded over HTTP against the old AuthController before the Auth module
 * replaced it; every branch matched except the two wrong-password messages,
 * which now equal the unknown-account message so the form can't tell which
 * accounts exist.
 *
 * Runs logged out with our own forms (not FluentAuth's). FluentAuth's own
 * login limiter is turned off for the run, since it counts failures per IP
 * across runs. Mail is not sent; the emailed codes are read from the mail filter.
 * The users this creates carry the fixture marker and are removed in the finally.
 */

use FluentSupport\App\Services\Helper;

return function () {

    $adminId = get_current_user_id();
    $marker = FsFactory::marker();
    $email = strtolower($marker) . '-auth@example.invalid';
    $password = 'Passw0rd!Passw0rd';

    $lastCode = null;
    $lastBody = null;
    $catchCode = function ($body, $code) use (&$lastCode, &$lastBody) {
        $lastCode = (string) $code;
        $lastBody = (string) $body;
        return $body;
    };
    $noMail = '__return_true';

    $originalRegistration = get_option('users_can_register');
    $originalBusiness = Helper::getOption('global_business_settings', []);

    // FluentAuth caches its settings; turn its per-IP login limit off for the run.
    $fluentAuthLimit = null;
    $fluentAuthHelper = '\FluentAuth\App\Helpers\Helper';
    if (class_exists($fluentAuthHelper) && property_exists($fluentAuthHelper, 'authSettings')) {
        $fluentAuthLimit = new ReflectionProperty($fluentAuthHelper, 'authSettings');
        $fluentAuthLimit->setAccessible(true);
        $fluentAuthHelper::getAuthSettings();
        $settings = (array) $fluentAuthLimit->getValue();
        $originalFluentAuth = $settings;
        $settings['login_try_limit'] = 0;
        $fluentAuthLimit->setValue(null, $settings);
    }

    $setTwoFa = function ($on) use ($originalBusiness) {
        Helper::updateOption('global_business_settings', array_merge((array) $originalBusiness, ['enable_two_fa' => $on ? 'yes' : 'no']));
    };

    $clearLimits = function () {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_fs\\_%' OR option_name LIKE '\\_transient\\_timeout\\_fs\\_%' OR option_name LIKE 'fs\\_rl\\_%'");
        wp_cache_flush();
    };

    // [status, sorted keys, message] of one call, made logged out.
    $call = function ($route, array $params) {
        wp_set_current_user(0);
        $result = FsTest::rest('POST', $route, $params);
        $data = is_array($result['data']) ? $result['data'] : [];
        $keys = array_keys($data);
        sort($keys);
        return [(int) $result['status'], $keys, (string) ($data['message'] ?? ''), $data];
    };

    $expect = function ($label, $actual, $status, array $keys, $message = null) {
        FsTest::assertSame($status, $actual[0], $label . ': status');
        FsTest::assertSame($keys, $actual[1], $label . ': keys');
        if ($message !== null) {
            FsTest::assertSame($message, $actual[2], $label . ': message');
        }
    };

    $hiddenValue = function ($html, $name) {
        return preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]*)"/', (string) $html, $m) ? html_entity_decode($m[1]) : '';
    };

    add_filter('fluent_support/use_fluent_auth_forms', '__return_false');
    add_filter('fluent_support/signup_verification_email_body', $catchCode, 99, 2);
    add_filter('pre_wp_mail', $noMail);

    try {
        if (Helper::getAuthProvider() !== 'fluent_support') {
            FsTest::case('auth contract', function () {
                FsTest::skip('FluentAuth forms setting is on in the lab');
            });
            return;
        }

        update_option('users_can_register', 1);
        $setTwoFa(false);
        $clearLimits();

        // The calls run logged out, so the nonces must be made for the logged-out user.
        wp_set_current_user(0);
        $signupNonce = wp_create_nonce('fluent_support_signup_nonce');
        $loginNonce = wp_create_nonce('fsupport_login_nonce');
        $resetNonce = wp_create_nonce('fluent_support_reset_pass_nonce');
        $signup = ['_fsupport_signup_nonce' => $signupNonce, 'first_name' => 'Cap', 'username' => $marker . 'auth', 'email' => $email, 'password' => $password];

        FsTest::case('auth_signup_contract', function () use ($call, $expect, $hiddenValue, $signup, $email, &$lastCode, $marker) {
            $expect('bad nonce', $call('/signup', ['_fsupport_signup_nonce' => 'nope', 'email' => $email]), 422, ['message'], 'Security verification failed. Please try again');
            $expect('invalid fields', $call('/signup', ['_fsupport_signup_nonce' => $signup['_fsupport_signup_nonce'], 'email' => 'not-an-email']), 422, ['email', 'first_name', 'password', 'username']);

            $step1 = $call('/signup', $signup);
            $expect('step 1', $step1, 200, ['verification_html']);
            $hash = $hiddenValue($step1[3]['verification_html'] ?? '', '_email_verification_hash');
            FsTest::assert($hash !== '' && $lastCode, 'a code was issued and emailed');

            $expect('wrong code', $call('/signup', $signup + ['_email_verification_hash' => $hash, '_email_verification_token' => '000000']), 422, ['message'], 'Please provide a valid verification code that was sent to your email address');
            $expect('unknown hash', $call('/signup', $signup + ['_email_verification_hash' => 'nohash', '_email_verification_token' => '123456']), 422, ['message'], 'Please provide a valid verification code that was sent to your email address');
            $expect('right code', $call('/signup', $signup + ['_email_verification_hash' => $hash, '_email_verification_token' => $lastCode]), 200, ['message', 'redirect'], 'Successfully registered to the site.');
            $expect('code reused', $call('/signup', $signup + ['_email_verification_hash' => $hash, '_email_verification_token' => $lastCode]), 422, ['message'], 'Your verification code has already been used. Please try again');

            FsTest::assert((bool) get_user_by('email', $email), 'the account exists');
        });

        FsTest::case('signup_email_does_not_render_first_name_as_html', function () use ($call, $expect, $signup, $clearLimits, $marker, &$lastBody) {
            $clearLimits();
            $html = '<a href="//evil.example/login">Verify now</a>';
            $expect('step 1', $call('/signup', ['first_name' => $html, 'username' => $marker . 'h', 'email' => 'h' . $signup['email']] + $signup), 200, ['verification_html']);
            FsTest::assert(strpos((string) $lastBody, '<a href="//evil.example') === false, 'the visitor-typed first name is not a link in the email');
            FsTest::assert(strpos((string) $lastBody, 'Verify now') !== false, 'the name text still appears in the greeting');
            $clearLimits();
        });

        FsTest::case('signup_first_name_length_and_links', function () use ($call, $expect, $signup, $clearLimits, $marker, &$lastBody) {
            $clearLimits();
            $try = function ($name, $suffix) use ($call, $signup, $marker) {
                return $call('/signup', ['first_name' => $name, 'username' => $marker . $suffix, 'email' => $suffix . $signup['email']] + $signup);
            };

            $links = [
                'https link'         => 'Visit https://evil.example now',
                'www link'           => 'See www.evil.example',
                'ftp link'           => 'ftp://evil.example',
                'link split by tags' => 'ht<b>tp</b>s://evil.example',
                'link as entities'   => 'https&#58;//evil.example',
                'bare domain'        => 'evil.example/login',
                'domain with port'   => 'evil.example:8080/login',
                'bare domain, caps'  => 'Go To EVIL.COM/LOGIN',
                'domain with query'  => 'evil.example?x=1',
                'non-Latin domain'   => 'пример.рф/login',
                'CJK domain'         => '田中.jp/x',
                'https link, caps'   => 'HTTPS://EVIL.EXAMPLE',
                'split by comment'   => 'ht<!-- x -->tps://evil.example',
                'www as entity'      => 'ww&#119;.evil.example',
                'www as hex entity'  => 'ww&#x77;.evil.example',
            ];
            foreach ($links as $label => $name) {
                $lastBody = null;
                $result = $try($name, md5($label));
                $expect($label, $result, 422, ['first_name']);
                FsTest::assert($lastBody === null, $label . ': no email was sent');
                FsTest::assertSame(['links' => 'First name cannot contain links.'], $result[3]['first_name'], $label . ': message');
            }

            $expect('61 characters', $try(str_repeat('a', 61), 'u3'), 422, ['first_name']);
            $expect('60 multibyte characters', $try(str_repeat('é', 60), 'u18'), 200, ['verification_html']);
            $expect('61 multibyte characters', $try(str_repeat('é', 61), 'u19'), 422, ['first_name']);
            $expect('60 characters', $try(str_repeat('a', 60), 'u4'), 200, ['verification_html']);

            $optional = function ($fields) {
                unset($fields['first_name']['required']);
                return $fields;
            };
            add_filter('fluent_support/registration_form_fields', $optional);
            try {
                $expect('optional name, 61 characters', $try(str_repeat('a', 61), 'u9'), 422, ['first_name']);
            } finally {
                remove_filter('fluent_support/registration_form_fields', $optional);
            }

            $longer = function () {
                return 100;
            };
            add_filter('fluent_support/signup_first_name_max_length', $longer);
            try {
                $expect('filtered limit, 100 characters', $try(str_repeat('a', 100), 'u10'), 200, ['verification_html']);
                $expect('filtered limit, 101 characters', $try(str_repeat('a', 101), 'u11'), 422, ['first_name']);
            } finally {
                remove_filter('fluent_support/signup_first_name_max_length', $longer);
            }

            $replaced = function ($rules) {
                $rules['first_name'] = 'required';
                return $rules;
            };
            add_filter('fluent_support/signup_validation_rules', $replaced);
            try {
                $expect('rules filter replaces the name rule, 61 characters', $try(str_repeat('a', 61), 'u15'), 422, ['first_name']);
            } finally {
                remove_filter('fluent_support/signup_validation_rules', $replaced);
            }

            $asArray = function ($rules) {
                $rules['first_name'] = ['required'];
                return $rules;
            };
            add_filter('fluent_support/signup_validation_rules', $asArray);
            try {
                $expect('name rule as an array, 61 characters', $try(str_repeat('a', 61), 'u16'), 422, ['first_name']);
                $expect('name rule as an array, 60 characters', $try(str_repeat('a', 60), 'u17'), 200, ['verification_html']);
            } finally {
                remove_filter('fluent_support/signup_validation_rules', $asArray);
            }

            $expect('non-Latin dotted name', $try('Иван.Петров', 'u21'), 200, ['verification_html']);
            $expect('dot between name parts', $try('St.Sabbir', 'u20'), 200, ['verification_html']);
            $expect('initials with spaces', $try('J. R. Smith', 'u14'), 200, ['verification_html']);
            $expect('numeric name', $try('123', 'u6'), 200, ['verification_html']);
            $expect('61 digits', $try(str_repeat('0', 61), 'u7'), 422, ['first_name']);
            $expect('array name', $try(['x'], 'u8'), 422, ['first_name']);

            $expect('apostrophe and ampersand', $try("Zoë O'Brien & Co", 'u5'), 200, ['verification_html']);
            FsTest::assert(strpos((string) $lastBody, 'Hello Zoë O&#039;Brien &amp; Co,') !== false, 'a normal name is greeted as typed, escaped once');
            $clearLimits();
        });

        FsTest::case('signup_code_step_rechecks_first_name', function () use ($call, $expect, $hiddenValue, $signup, $clearLimits, $marker, &$lastCode) {
            $clearLimits();
            $fields = ['username' => $marker . 'cs', 'email' => 'cs' . $signup['email']] + $signup;
            $step1 = $call('/signup', $fields);
            $expect('step 1', $step1, 200, ['verification_html']);
            $hash = $hiddenValue($step1[3]['verification_html'] ?? '', '_email_verification_hash');
            $code = $lastCode;

            $changed = ['first_name' => 'Visit https://evil.example'] + $fields;
            $expect('code step, link name', $call('/signup', $changed + ['_email_verification_hash' => $hash, '_email_verification_token' => $code]), 422, ['first_name']);
            FsTest::assert(!get_user_by('email', $fields['email']), 'no account was created for the rejected name');

            $expect('code step, clean name, same code', $call('/signup', $fields + ['_email_verification_hash' => $hash, '_email_verification_token' => $code]), 200, ['message', 'redirect']);
            FsTest::assert((bool) get_user_by('email', $fields['email']), 'the code was not used up by the rejected try');
            $clearLimits();
        });

        FsTest::case('signup_stores_first_name_as_plain_text', function () use ($call, $expect, $hiddenValue, $signup, $clearLimits, $marker, &$lastCode) {
            $clearLimits();
            $fields = ['first_name' => "<b>Zoë</b> O'Brien", 'username' => $marker . 'pt', 'email' => 'pt' . $signup['email']] + $signup;
            $step1 = $call('/signup', $fields);
            $expect('step 1', $step1, 200, ['verification_html']);
            $hash = $hiddenValue($step1[3]['verification_html'] ?? '', '_email_verification_hash');
            $expect('code step', $call('/signup', $fields + ['_email_verification_hash' => $hash, '_email_verification_token' => $lastCode]), 200, ['message', 'redirect']);

            $user = get_user_by('email', $fields['email']);
            FsTest::assert((bool) $user, 'the account exists');
            FsTest::assertSame('Zoë O\'Brien', $user->first_name, 'tags are gone from the stored first name');
            FsTest::assert(strpos($user->display_name, '<') === false, 'the display name has no markup');
            $clearLimits();
        });

        FsTest::case('signup_last_name_checks', function () use ($call, $expect, $signup, $clearLimits, $marker) {
            $clearLimits();
            $try = function ($name, $suffix) use ($call, $signup, $marker) {
                return $call('/signup', ['last_name' => $name, 'username' => $marker . $suffix, 'email' => $suffix . $signup['email']] + $signup);
            };

            $links = [
                'https link'       => 'https://evil.example',
                'www link'         => 'www.evil.example',
                'ftp link'         => 'ftp://evil.example',
                'bare domain'      => 'evil.example/login',
                'domain with port' => 'evil.example:8080/login',
                'bare domain caps' => 'EVIL.COM/LOGIN',
                'split by comment' => 'ht<!-- x -->tps://evil.example',
                'www as entity'    => 'ww&#119;.evil.example',
                'non-Latin domain' => 'пример.рф/login',
            ];
            foreach ($links as $label => $name) {
                $result = $try($name, 'l' . md5($label));
                $expect('last name, ' . $label, $result, 422, ['last_name']);
                FsTest::assertSame(['links' => 'Last name cannot contain links.'], $result[3]['last_name'], 'last name, ' . $label . ': message');
            }

            $expect('last name 61 characters', $try(str_repeat('a', 61), 'l1'), 422, ['last_name']);
            $expect('last name 61 multibyte characters', $try(str_repeat('é', 61), 'l2'), 422, ['last_name']);
            $expect('last name 60 characters', $try(str_repeat('a', 60), 'l3'), 200, ['verification_html']);
            $expect('last name array', $try(['x'], 'l4'), 422, ['last_name']);
            $expect('last name with a dot', $try('St.Sabbir', 'l8'), 200, ['verification_html']);
            $expect('last name left out', $call('/signup', ['username' => $marker . 'l5', 'email' => 'l5' . $signup['email']] + $signup), 200, ['verification_html']);
            $expect('last name with an apostrophe', $try("O'Brien-Smith Jr.", 'l6'), 200, ['verification_html']);
            $expect('both names bad', $call('/signup', ['first_name' => 'evil.com/x', 'last_name' => 'evil.com/x', 'username' => $marker . 'l7', 'email' => 'l7' . $signup['email']] + $signup), 422, ['first_name', 'last_name']);
            $clearLimits();
        });

        FsTest::case('signup_long_names_are_stored', function () use ($call, $expect, $hiddenValue, $signup, $clearLimits, $marker, &$lastCode) {
            $clearLimits();
            $fields = ['first_name' => str_repeat('a', 60), 'last_name' => str_repeat('b', 60), 'username' => $marker . 'ln', 'email' => 'ln' . $signup['email']] + $signup;
            $step1 = $call('/signup', $fields);
            $expect('step 1', $step1, 200, ['verification_html']);
            $hash = $hiddenValue($step1[3]['verification_html'] ?? '', '_email_verification_hash');
            $expect('code step', $call('/signup', $fields + ['_email_verification_hash' => $hash, '_email_verification_token' => $lastCode]), 200, ['message', 'redirect']);

            $user = get_user_by('email', $fields['email']);
            FsTest::assertSame($fields['first_name'], $user->first_name, 'the longest first name is stored');
            FsTest::assertSame($fields['last_name'], $user->last_name, 'the longest last name is stored');
            FsTest::assertSame($fields['first_name'] . ' ' . $fields['last_name'], $user->display_name, 'the display name is both names');
            $clearLimits();
        });

        FsTest::case('signup_stores_non_latin_names', function () use ($call, $expect, $hiddenValue, $signup, $clearLimits, $marker, &$lastCode) {
            $clearLimits();
            foreach (['Иван' => 'Петров', '田中' => '太郎', 'সাব্বির' => 'আহমেদ', 'محمد' => 'علي'] as $first => $last) {
                $key = substr(md5($first), 0, 6);
                $fields = ['first_name' => $first, 'last_name' => $last, 'username' => $marker . $key, 'email' => $key . $signup['email']] + $signup;
                $step1 = $call('/signup', $fields);
                $hash = $hiddenValue($step1[3]['verification_html'] ?? '', '_email_verification_hash');
                $expect($first . ', code step', $call('/signup', $fields + ['_email_verification_hash' => $hash, '_email_verification_token' => $lastCode]), 200, ['message', 'redirect']);

                $user = get_user_by('email', $fields['email']);
                FsTest::assertSame($first, $user->first_name, $first . ': first name is stored');
                FsTest::assertSame($last, $user->last_name, $first . ': last name is stored');
                FsTest::assertSame($first . ' ' . $last, $user->display_name, $first . ': display name is both names');
            }
            $clearLimits();
        });

        FsTest::case('signup_nicename_follows_the_name_when_core_accepts_it', function () use ($call, $expect, $hiddenValue, $signup, $clearLimits, $marker, &$lastCode) {
            $clearLimits();
            $key = substr(md5('nicename'), 0, 6);
            $cases = [
                'latin name'        => ['Zed' . $key, 'Smith', sanitize_title('Zed' . $key . ' Smith')],
                'non-Latin name'    => ['محمد', 'علي', null],
                'over 50 character' => [str_repeat('a', 55), 'Smith', null],
            ];
            foreach ($cases as $label => [$first, $last, $nicename]) {
                $login = $marker . 'n' . substr(md5($label), 0, 5);
                $fields = ['first_name' => $first, 'last_name' => $last, 'username' => $login, 'email' => 'n' . substr(md5($label), 0, 5) . $signup['email']] + $signup;
                $step1 = $call('/signup', $fields);
                $hash = $hiddenValue($step1[3]['verification_html'] ?? '', '_email_verification_hash');
                $expect($label . ', code step', $call('/signup', $fields + ['_email_verification_hash' => $hash, '_email_verification_token' => $lastCode]), 200, ['message', 'redirect']);

                $user = get_user_by('email', $fields['email']);
                // A nicename core would reject is skipped, so the one set at creation (from the username) stays.
                FsTest::assertSame($nicename ?? sanitize_title($login), $user->user_nicename, $label . ': nicename');
                FsTest::assertSame($first . ' ' . $last, $user->display_name, $label . ': name still stored');
            }
            $clearLimits();
        });

        FsTest::case('auth_signup_gate_and_rate_limit_contract', function () use ($call, $expect, $signup, $clearLimits, $marker) {
            update_option('users_can_register', 0);
            $expect('registration off', $call('/signup', ['username' => $marker . 'b', 'email' => 'b' . $signup['email']] + $signup), 403, ['message'], 'User registration is not enabled on this site.');
            update_option('users_can_register', 1);

            $clearLimits();
            $again = ['username' => $marker . 'r', 'email' => 'r' . $signup['email']] + $signup;
            for ($i = 0; $i < 5; $i++) {
                $call('/signup', $again);
            }
            $expect('rate limited', $call('/signup', $again), 429, ['message'], 'Too many verification code requests. Please try again later.');
            $clearLimits();
        });

        FsTest::case('signup_code_guesses_are_counted_even_when_parallel', function () use ($marker) {
            $type = \FluentSupport\App\Modules\Auth\AuthService::SIGNUP_CODE;
            list($hash, $code) = \FluentSupport\App\Modules\Auth\AuthService::issueCode($type, ['email' => 'otp' . $marker . '@example.invalid']);
            $used = function () use ($type, $hash) {
                return (int) \FluentSupport\App\Modules\Auth\AuthService::codeRecord($type, $hash)['used_count'];
            };

            FsTest::assertSame('wrong', \FluentSupport\App\Modules\Auth\AuthService::consumeCode($type, $hash, '000000'), 'a wrong guess');
            FsTest::assertSame(1, $used(), 'the wrong guess is counted');

            // Another request wins the swap between this one's read and its write.
            $rival = function ($sql) use ($hash, $type, &$rival) {
                if (stripos($sql, 'update ') === 0 && strpos($sql, $hash) !== false) {
                    remove_filter('query', $rival);
                    $row = \FluentSupport\App\Models\Meta::where('object_type', $type)->where('key', $hash)->first();
                    $record = \FluentSupport\App\Services\Helper::safeUnserialize($row->value);
                    $record['used_count']++;
                    \FluentSupport\App\Models\Meta::where('id', $row->id)->update(['value' => maybe_serialize($record)]);
                }
                return $sql;
            };
            add_filter('query', $rival);
            try {
                $result = \FluentSupport\App\Modules\Auth\AuthService::consumeCode($type, $hash, $code);
            } finally {
                remove_filter('query', $rival);
            }

            FsTest::assertSame('wrong', $result, 'a guess that lost the swap is refused unchecked');
            FsTest::assertSame(2, $used(), 'both parallel guesses are counted');
            FsTest::assert(is_array(\FluentSupport\App\Modules\Auth\AuthService::consumeCode($type, $hash, $code)), 'the right code still works on a later try');
            \FluentSupport\App\Models\Meta::where('object_type', $type)->where('key', $hash)->delete();
        });

        FsTest::case('signup_code_allows_five_guesses', function () use ($marker) {
            $type = \FluentSupport\App\Modules\Auth\AuthService::SIGNUP_CODE;
            list($hash, $code) = \FluentSupport\App\Modules\Auth\AuthService::issueCode($type, ['email' => 'five' . $marker . '@example.invalid']);
            for ($i = 1; $i <= 5; $i++) {
                FsTest::assertSame('wrong', \FluentSupport\App\Modules\Auth\AuthService::consumeCode($type, $hash, '00000' . $i), 'guess ' . $i);
            }
            FsTest::assertSame('expired', \FluentSupport\App\Modules\Auth\AuthService::consumeCode($type, $hash, $code), 'the right code after 5 wrong guesses');
            \FluentSupport\App\Models\Meta::where('object_type', $type)->where('key', $hash)->delete();
        });

        FsTest::case('login_code_allows_five_guesses', function () {
            $type = \FluentSupport\App\Modules\Auth\AuthService::LOGIN_CODE;
            list($hash, $code) = \FluentSupport\App\Modules\Auth\AuthService::issueCode($type, ['user_id' => 999999, 'user_email' => 'five-login@example.invalid']);
            for ($i = 1; $i <= 5; $i++) {
                FsTest::assertSame('wrong', \FluentSupport\App\Modules\Auth\AuthService::consumeCode($type, $hash, '00000' . $i), 'guess ' . $i);
            }
            FsTest::assertSame('expired', \FluentSupport\App\Modules\Auth\AuthService::consumeCode($type, $hash, $code), 'the right code after 5 wrong guesses');
            \FluentSupport\App\Models\Meta::where('object_type', $type)->where('key', $hash)->delete();
        });

        FsTest::case('signup_code_step_is_rate_limited_by_ip', function () use ($call, $expect, $signup, $clearLimits, $marker) {
            $clearLimits();
            $guess = ['username' => $marker . 'ip', 'email' => 'ip' . $signup['email'], '_email_verification_hash' => 'nohash', '_email_verification_token' => '123456'] + $signup;
            // A new address each time, so only the IP limit can trip.
            for ($i = 0; $i < 20; $i++) {
                $call('/signup', ['email' => $i . $guess['email']] + $guess);
            }
            $expect('code step limited', $call('/signup', ['email' => 'last' . $guess['email']] + $guess), 429, ['message'], 'Too many verification attempts. Please try again after 15 minutes.');
            $clearLimits();
        });

        FsTest::case('signup_code_step_is_rate_limited_by_the_codes_email', function () use ($call, $expect, $signup, $clearLimits, $marker) {
            $clearLimits();
            $type = \FluentSupport\App\Modules\Auth\AuthService::SIGNUP_CODE;
            list($hash) = \FluentSupport\App\Modules\Auth\AuthService::issueCode($type, ['email' => 'em' . $marker . '@example.invalid']);
            $guess = ['username' => $marker . 'em', '_email_verification_hash' => $hash, '_email_verification_token' => '123456'] + $signup;
            // A different submitted address each time must not reset the count.
            for ($i = 0; $i < 10; $i++) {
                $call('/signup', ['email' => $i . 'x' . $signup['email']] + $guess);
            }
            $expect('limited by the code\'s email', $call('/signup', ['email' => 'last' . $signup['email']] + $guess), 429, ['message'], 'Too many verification attempts. Please try again after 15 minutes.');
            \FluentSupport\App\Models\Meta::where('object_type', $type)->where('key', $hash)->delete();
            $clearLimits();
        });

        FsTest::case('auth_login_contract', function () use ($call, $expect, $loginNonce, $email, $password, $clearLimits) {
            $expect('bad nonce', $call('/login', ['_support_login_nonce' => 'nope', 'log' => $email, 'pwd' => 'x']), 403, ['message'], 'Security verification failed');
            $expect('missing password', $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email]), 403, ['message'], 'Email and Password is required');
            $expect('unknown account', $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => 'nobody-' . $email, 'pwd' => 'x']), 403, ['message'], 'Email or Password is not valid. Please try again');
            $expect('wrong password', $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email, 'pwd' => 'wrong']), 403, ['message'], 'Email or Password is not valid. Please try again');
            $expect('right password', $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email, 'pwd' => $password]), 200, ['redirect']);

            $clearLimits();
            for ($i = 0; $i < 5; $i++) {
                $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email, 'pwd' => 'wrong']);
            }
            $expect('rate limited', $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email, 'pwd' => $password]), 429, ['message'], 'Too many login attempts. Please try again after 15 minutes.');
            $clearLimits();
            // Successful logins count too: the attempt is counted before the password is checked.
            for ($i = 0; $i < 5; $i++) {
                $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email, 'pwd' => $password]);
            }
            $expect('rate limited after 5 logins', $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email, 'pwd' => $password]), 429, ['message'], 'Too many login attempts. Please try again after 15 minutes.');
            $clearLimits();

            // Requests the IP limit refuses must not use up the account's allowance: 20 from one IP,
            // then the right password from another IP (a fresh IP counter) still logs in.
            for ($i = 0; $i < 20; $i++) {
                $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email, 'pwd' => 'wrong']);
            }
            $user = get_user_by('email', $email);
            $ipRows = 'fs_rl_' . md5('fs_login_ip_' . wp_hash($user->ID . '|' . Helper::getIp())) . '_';
            global $wpdb;
            $accountRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('fs_rl_' . md5('fs_login_act_' . wp_hash($user->ID)) . '_') . '%'));
            FsTest::assertSame(5, $accountRows, 'only the 5 checked attempts count against the account');
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($ipRows) . '%'));
            $expect('other IP after 20 from one IP', $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email, 'pwd' => $password]), 200, ['redirect']);
            $clearLimits();
        });

        FsTest::case('auth_login_code_contract', function () use ($call, $expect, $hiddenValue, $setTwoFa, $loginNonce, $email, $password, &$lastCode) {
            $setTwoFa(true);
            try {
                $expect('2FA wrong password', $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email, 'pwd' => 'wrong']), 403, ['message'], 'Email or Password is not valid. Please try again');

                $prompt = $call('/login', ['_support_login_nonce' => $loginNonce, 'log' => $email, 'pwd' => $password]);
                $expect('2FA prompt', $prompt, 200, ['load_2fa', 'two_fa_form']);
                $hash = $hiddenValue($prompt[3]['two_fa_form'] ?? '', 'login_hash');
                FsTest::assert($hash !== '' && $lastCode, 'a login code was issued and emailed');

                $expect('missing code', $call('/two_fa', ['login_hash' => $hash]), 423, ['message'], 'Please provide a valid login code');
                $expect('wrong code', $call('/two_fa', ['login_hash' => $hash, 'login_passcode' => '000000']), 423, ['message'], 'Invalid verification code');
                $expect('right code', $call('/two_fa', ['login_hash' => $hash, 'login_passcode' => $lastCode]), 200, ['redirect']);
                $expect('code reused', $call('/two_fa', ['login_hash' => $hash, 'login_passcode' => $lastCode]), 423, ['message'], 'Sorry, your login code has been expired. Please try to login again');
                $expect('unknown hash', $call('/two_fa', ['login_hash' => 'nohash', 'login_passcode' => '123456']), 423, ['message'], 'Your provided code or url is not valid');
            } finally {
                $setTwoFa(false);
            }
        });

        FsTest::case('auth_reset_password_contract', function () use ($call, $expect, $resetNonce, $email, $clearLimits) {
            $sent = 'If an account matches that username or email, a password reset link has been sent. Please check your inbox, including the spam folder.';

            $expect('bad nonce', $call('/reset_pass', ['_fsupport_reset_pass_nonce' => 'nope', 'user_login' => $email]), 422, ['message'], 'Security verification failed. Please try again');
            $expect('empty', $call('/reset_pass', ['_fsupport_reset_pass_nonce' => $resetNonce, 'user_login' => '']), 422, ['message'], 'Username or email is required.');
            $expect('unknown account', $call('/reset_pass', ['_fsupport_reset_pass_nonce' => $resetNonce, 'user_login' => 'nobody-' . $email]), 200, ['message'], $sent);
            $expect('known account', $call('/reset_pass', ['_fsupport_reset_pass_nonce' => $resetNonce, 'user_login' => $email]), 200, ['message'], $sent);
            $expect('within cooldown', $call('/reset_pass', ['_fsupport_reset_pass_nonce' => $resetNonce, 'user_login' => $email]), 200, ['message'], $sent);
            $clearLimits();
        });
    } finally {
        remove_filter('fluent_support/use_fluent_auth_forms', '__return_false');
        remove_filter('fluent_support/signup_verification_email_body', $catchCode, 99);
        remove_filter('pre_wp_mail', $noMail);
        update_option('users_can_register', $originalRegistration);
        Helper::updateOption('global_business_settings', $originalBusiness);
        if ($fluentAuthLimit) {
            $fluentAuthLimit->setValue(null, $originalFluentAuth);
        }

        require_once ABSPATH . 'wp-admin/includes/user.php';
        foreach (get_users(['search' => '*' . strtolower($marker) . '*', 'search_columns' => ['user_login', 'user_email'], 'fields' => 'ID']) as $userId) {
            wp_delete_user($userId);
        }
        \FluentSupport\App\Models\Customer::where('email', 'LIKE', '%' . strtolower($marker) . '%auth@example.invalid')->delete();
        wp_set_current_user($adminId);
    }
};
