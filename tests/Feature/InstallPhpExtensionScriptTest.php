<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Seen in production: php:extension:intl reported "Installed php-intl for PHP version(s):
 * 8.2 8.3 8.4 8.5" while the PHP 8.4 site still had no intl. The reload's failure was
 * swallowed ("|| true") and nothing checked that FPM actually loaded the extension.
 */
class InstallPhpExtensionScriptTest extends TestCase
{
    private function script(): string
    {
        return file_get_contents(resource_path('scripts/install-php-extension.sh'));
    }

    public function test_a_failed_reload_falls_back_to_a_restart_instead_of_being_ignored(): void
    {
        $script = $this->script();

        $this->assertStringNotContainsString('systemctl reload "php${version}-fpm" 2>/dev/null || true', $script);
        $this->assertStringContainsString('systemctl reload-or-restart "php${version}-fpm"', $script);
    }

    public function test_the_extension_is_verified_in_each_fpm_module_list(): void
    {
        $script = $this->script();

        $this->assertStringContainsString('"php-fpm${version}" -m', $script);
        $this->assertStringContainsString('not_loaded', $script);
    }
}
