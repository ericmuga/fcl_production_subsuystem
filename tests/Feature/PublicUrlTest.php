<?php

namespace Tests\Feature;

use Tests\TestCase;

class PublicUrlTest extends TestCase
{
    public function test_loopback_http_uses_local_forms_assets_and_session_cookie(): void
    {
        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost:8443',
            'SERVER_PORT' => 8443,
            'HTTPS' => 'off',
        ])->get('http://localhost:8443/')->assertOk()
            ->assertSee('action="http://localhost:8443"', false)
            ->assertSee('http://localhost:8443/assets/', false);
    }

    public function test_network_peer_cannot_select_local_origin_with_host_header(): void
    {
        $publicUrl = rtrim(config('app.url'), '/');
        $this->withServerVariables([
            'REMOTE_ADDR' => '172.16.10.5',
            'HTTP_HOST' => 'localhost:8443',
            'SERVER_PORT' => 8443,
            'HTTPS' => 'off',
        ])->get('http://localhost:8443/')->assertOk()->assertSee('action="'.$publicUrl.'"', false);
    }

    public function test_login_form_uses_public_url_when_upstream_host_is_private(): void
    {
        $publicUrl = rtrim(config('app.url'), '/');

        $this->withServerVariables([
            'HTTP_HOST' => '172.16.0.9:8443',
            'SERVER_PORT' => 8443,
            'HTTPS' => 'on',
        ])->get('/')->assertOk()->assertSee('action="'.$publicUrl.'"', false);
    }

    public function test_login_form_keeps_configured_scheme_when_upstream_scheme_differs(): void
    {
        $publicUrl = rtrim(config('app.url'), '/');
        $publicIsHttps = parse_url($publicUrl, PHP_URL_SCHEME) === 'https';

        $this->withServerVariables([
            'HTTP_HOST' => '172.16.0.9:8000',
            'SERVER_PORT' => $publicIsHttps ? 80 : 443,
            'HTTPS' => $publicIsHttps ? 'off' : 'on',
        ])->get('/')->assertOk()->assertSee('action="'.$publicUrl.'"', false);
    }
}
