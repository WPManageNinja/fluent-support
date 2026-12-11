<?php
/**
 * Our bundled Parsedown is namespaced, so it must load cleanly next to another
 * plugin's global \Parsedown (EDD Software Licensing ships 1.7.4), in either
 * load order, and every caller must get our copy, not the other plugin's.
 *
 * Each case runs in a fresh PHP process: load order cannot be controlled once
 * WordPress has booted and an earlier suite may already have loaded the class.
 */

return function () {

    $ourFile = FLUENT_SUPPORT_PLUGIN_PATH . 'app/Services/Parser/Parsedown.php';

    // Runs $body in a fresh PHP process and returns the PHP diagnostics it raised
    // plus whatever it echoed as JSON.
    $runIsolated = function ($body, $phpFlags = '') use ($ourFile) {
        $script = wp_tempnam('fs-parsedown');
        $code = '<?php' . "\n"
            . 'error_reporting(E_ALL);' . "\n"
            . 'define("ABSPATH", ' . var_export(ABSPATH, true) . ');' . "\n"
            . '$fsErrors = [];' . "\n"
            . 'set_error_handler(function ($no, $str, $file, $line) use (&$fsErrors) { $fsErrors[] = $str . " (line " . $line . ")"; return true; });' . "\n"
            . '$fsOurFile = ' . var_export($ourFile, true) . ';' . "\n"
            . '$fsOut = [];' . "\n"
            . $body . "\n"
            . 'echo json_encode(["errors" => $fsErrors, "out" => $fsOut]);' . "\n";

        try {
            file_put_contents($script, $code);
            $raw = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . $phpFlags . ' ' . escapeshellarg($script) . ' 2>&1');
        } finally {
            @unlink($script);
        }

        $result = json_decode((string)$raw, true);
        if (!is_array($result)) {
            FsTest::fail('isolated PHP run produced no JSON: ' . $raw);
            return null;
        }

        return $result;
    };

    // A stand-in for another plugin's global Parsedown. Its text() output is
    // distinct so a case can tell which class actually rendered.
    $declareGlobal = function ($version) {
        return 'eval(' . var_export('class Parsedown { const version = ' . var_export($version, true) . '; function text($t) { return "GLOBAL"; } }', true) . ');';
    };

    $assertOursRenders = 'require_once $fsOurFile;'
        . '$fsP = new \FluentSupport\App\Services\Parser\Parsedown();'
        . '$fsOut["class"] = (new ReflectionClass($fsP))->getName();'
        . '$fsOut["html"] = $fsP->text("**bold**");'
        . '$fsOut["global_text"] = class_exists("Parsedown", false) ? (new \Parsedown())->text("x") : null;';

    $checkOurs = function ($result, $label) {
        FsTest::assertSame([], $result['errors'], $label . ': PHP diagnostics while loading Parsedown');
        FsTest::assertSame('FluentSupport\App\Services\Parser\Parsedown', $result['out']['class'], $label . ': resolved class');
        FsTest::assert(strpos((string)$result['out']['html'], '<strong>bold</strong>') !== false, $label . ': our Parsedown renders markdown, got ' . $result['out']['html']);
        FsTest::assertSame('GLOBAL', $result['out']['global_text'], $label . ': other plugin\'s global Parsedown left untouched');
    };

    FsTest::case('global_parsedown_1_7_loaded_first_does_not_warn', function () use ($runIsolated, $declareGlobal, $assertOursRenders, $checkOurs) {
        $result = $runIsolated($declareGlobal('1.7.4') . $assertOursRenders);
        if ($result) {
            $checkOurs($result, 'global 1.7.4 first');
        }
    });

    FsTest::case('global_parsedown_1_8_loaded_first_does_not_warn', function () use ($runIsolated, $declareGlobal, $assertOursRenders, $checkOurs) {
        $result = $runIsolated($declareGlobal('1.8.0') . $assertOursRenders);
        if ($result) {
            $checkOurs($result, 'global 1.8.0 first');
        }
    });

    FsTest::case('global_parsedown_loaded_after_ours_does_not_conflict', function () use ($runIsolated, $declareGlobal, $assertOursRenders, $checkOurs) {
        $result = $runIsolated('require_once $fsOurFile;' . $declareGlobal('1.7.4') . $assertOursRenders);
        if ($result) {
            $checkOurs($result, 'global loaded after ours');
        }
    });

    FsTest::case('parsedown_without_global_copy_renders', function () use ($runIsolated, $assertOursRenders) {
        $result = $runIsolated($assertOursRenders);
        if ($result) {
            FsTest::assertSame([], $result['errors'], 'no global: PHP diagnostics');
            FsTest::assert(strpos((string)$result['out']['html'], '<strong>bold</strong>') !== false, 'no global: renders markdown');
            FsTest::assertSame(null, $result['out']['global_text'], 'no global: our file must not declare a global Parsedown');
        }
    });

    // A site preloading the file with a plain include (not _once) after our
    // class is already loaded must not hit a fatal redeclare.
    FsTest::case('file_included_again_after_class_loaded_does_not_fatal', function () use ($runIsolated, $declareGlobal, $assertOursRenders, $checkOurs) {
        $result = $runIsolated($declareGlobal('1.7.4') . 'require_once $fsOurFile; include $fsOurFile;' . $assertOursRenders);
        if ($result) {
            $checkOurs($result, 'included twice');
        }
    });

    // The same second include with OPcache on, where a class declared
    // unconditionally is early-bound and an in-file return cannot stop it.
    foreach (['off' => '-d opcache.enable_cli=0', 'on' => '-d opcache.enable_cli=1 -d opcache.file_update_protection=0'] as $mode => $flags) {
        FsTest::case('file_included_again_with_opcache_' . $mode, function () use ($runIsolated, $declareGlobal, $assertOursRenders, $checkOurs, $flags, $mode) {
            $result = $runIsolated($declareGlobal('1.7.4') . 'require_once $fsOurFile; @include $fsOurFile; include $fsOurFile;' . $assertOursRenders, $flags);
            if ($result) {
                $checkOurs($result, 'opcache ' . $mode);
            }
        });
    }

    // The customer's exact order: the real Composer autoloader loads our class
    // first, then the file is included again.
    foreach (['off' => '-d opcache.enable_cli=0', 'on' => '-d opcache.enable_cli=1 -d opcache.file_update_protection=0'] as $mode => $flags) {
        FsTest::case('autoloaded_then_included_again_with_opcache_' . $mode, function () use ($runIsolated, $declareGlobal, $checkOurs, $flags, $mode) {
            $body = $declareGlobal('1.7.4')
                . 'require_once ' . var_export(FLUENT_SUPPORT_PLUGIN_PATH . 'vendor/autoload.php', true) . ';'
                . '$fsOut["autoloaded"] = class_exists("FluentSupport\\App\\Services\\Parser\\Parsedown");'
                . '@include $fsOurFile; include $fsOurFile;'
                . '$fsP = new \FluentSupport\App\Services\Parser\Parsedown();'
                . '$fsOut["class"] = get_class($fsP);'
                . '$fsOut["html"] = $fsP->text("**bold**");'
                . '$fsOut["global_text"] = (new \Parsedown())->text("x");';
            $result = $runIsolated($body, $flags);
            if ($result) {
                FsTest::assertSame(true, $result['out']['autoloaded'], 'autoloader loaded our class (' . $mode . ')');
                $checkOurs($result, 'autoloaded then included, opcache ' . $mode);
            }
        });
    }

    FsTest::case('direct_access_without_abspath_exits', function () use ($ourFile) {
        $raw = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('include ' . var_export($ourFile, true) . '; echo class_exists("FluentSupport\\\\App\\\\Services\\\\Parser\\\\Parsedown", false) ? "DECLARED" : "NOT_DECLARED";') . ' 2>&1');
        FsTest::assertSame('', (string)$raw, 'direct access must exit before declaring anything, got ' . $raw);
    });
};
