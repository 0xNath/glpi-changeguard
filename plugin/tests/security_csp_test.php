<?php

declare(strict_types=1);

/**
 * Regression tests for Strict-CSP & DOM-XSS hygiene in glpi-changeguard assets.
 */

require_once __DIR__ . '/bootstrap.php';

$t = new TestRunner('security_csp_test');

$t->test('changeguard.js uses zero innerHTML, outerHTML, or document.write sinks', function (): void {
    $jsPath = dirname(__DIR__) . '/public/js/changeguard.js';
    assertTrue(is_file($jsPath), 'public/js/changeguard.js must exist');
    $js = (string) file_get_contents($jsPath);

    assertSame(0, preg_match('/\b(innerHTML|outerHTML|document\.write|insertAdjacentHTML)\b/', $js), 'JS must not use unsafe HTML sinks');
});

$t->test('front templates and HTML builders contain no inline scripts, styles, or event handlers', function (): void {
    $pluginRoot = dirname(__DIR__);
    $files = array_merge(
        glob($pluginRoot . '/front/*.php') ?: [],
        glob($pluginRoot . '/src/*.php') ?: []
    );

    foreach ($files as $file) {
        $src = (string) file_get_contents($file);
        $rel = basename(dirname($file)) . '/' . basename($file);
        assertSame(0, preg_match('/<script(?![^>]*\bsrc=)/i', $src), "Inline <script> detected in {$rel}");
        assertSame(0, preg_match('/<style\b/i', $src), "Inline <style> detected in {$rel}");
        assertSame(0, preg_match('/\bstyle\s*=/i', $src), "Inline style= attribute detected in {$rel}");
        assertSame(0, preg_match('/\bon(click|change|submit|load|error|mouseover|keyup|keydown|input|focus|blur)\s*=/i', $src), "Inline event handler detected in {$rel}");
    }
});

exit($t->summary());
