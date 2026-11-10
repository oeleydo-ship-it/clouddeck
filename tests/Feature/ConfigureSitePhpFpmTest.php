<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * "php-fpm8.4 -t" can pass while "systemctl restart php8.4-fpm" still fails: the config test
 * does not see a second pool claiming the site's socket, and a unit left in the "failed"
 * state keeps failing. The deploy then stops with only "Job for php8.4-fpm.service failed",
 * and the site answers "Not Found" because Nginx has no PHP behind it.
 */
class ConfigureSitePhpFpmTest extends TestCase
{
    private function script(): string
    {
        return file_get_contents(resource_path('scripts/configure-site.sh'));
    }

    public function test_any_pool_claiming_the_site_socket_is_removed_not_only_same_named_ones(): void
    {
        $script = $this->script();

        // Every pool file of every installed version is checked by its listen address.
        $this->assertStringContainsString('for pool in /etc/php/*/fpm/pool.d/*.conf; do', $script);
        $this->assertStringContainsString('SITE_SOCKET="/run/php/uplary-${DOMAIN}.sock"', $script);
        $this->assertStringContainsString('pool_listen "${pool}"', $script);
    }

    public function test_another_sites_duplicate_pool_in_this_version_is_set_aside_not_deleted(): void
    {
        // Seen in production: "Another FPM instance seems to already listen on
        // /run/php/uplary-leadsavor.com.sock" stopped php8.4-fpm for every site on it.
        $script = $this->script();

        $this->assertStringContainsString('for pool in /etc/php/"${PHP_VERSION}"/fpm/pool.d/*.conf; do', $script);
        $this->assertStringContainsString('systemctl is-active --quiet "php${other_version}-fpm"', $script);
        $this->assertStringContainsString('mv -f "${pool}" "${pool}.uplary-disabled"', $script);
        $this->assertLessThan(
            strpos($script, '"php-fpm${PHP_VERSION}" -t'),
            strpos($script, '.uplary-disabled'),
            'Duplicates must be set aside before the version is tested and started.'
        );
    }

    public function test_a_failed_unit_is_reset_and_restarted_once(): void
    {
        $script = $this->script();

        $this->assertStringContainsString('systemctl reset-failed "php${PHP_VERSION}-fpm"', $script);
        $this->assertGreaterThan(
            strpos($script, 'systemctl reset-failed "php${PHP_VERSION}-fpm"'),
            strpos($script, 'systemctl restart "php${PHP_VERSION}-fpm"'),
            'The unit must be reset before the retry, or systemd refuses to start it again.'
        );
    }

    public function test_a_start_failure_prints_the_service_error_into_the_deploy_log(): void
    {
        $script = $this->script();

        $this->assertStringContainsString('journalctl -u "php${PHP_VERSION}-fpm" --no-pager -n 40', $script);
        $this->assertStringContainsString('/var/log/php${PHP_VERSION}-fpm.log', $script);
        $this->assertStringContainsString('failed to start', $script);
    }
}
