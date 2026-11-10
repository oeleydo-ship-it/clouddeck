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

    public function test_fastcgi_header_buffers_are_raised_for_every_site_on_the_server(): void
    {
        // Seen in production: an 8.7 KB response header (Vite Link preloads, CSP, cookies) made
        // Nginx answer 502 "upstream sent too big header" with the stock 4 KB buffer.
        $script = $this->script();

        $this->assertStringContainsString('/etc/nginx/conf.d/uplary-fastcgi-buffers.conf', $script);
        $this->assertStringContainsString('fastcgi_buffer_size 32k;', $script);
        $this->assertStringContainsString('fastcgi_buffers 16 16k;', $script);
        // A server that already sets these at http level would reject a duplicate: back out.
        $this->assertStringContainsString('rm -f "${FASTCGI_BUFFERS}"', $script);
        $this->assertLessThan(strrpos($script, 'systemctl reload nginx'), strpos($script, 'uplary-fastcgi-buffers.conf'));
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
