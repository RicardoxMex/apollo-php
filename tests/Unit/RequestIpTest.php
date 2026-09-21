<?php

namespace Tests\Unit;

use Apollo\Core\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * SEC (F-B04-02): `Request::ip()` no confía en headers de proxy por defecto
 * (X-Forwarded-For es spoofeable por el cliente); solo con TRUST_PROXY=true.
 */
class RequestIpTest extends TestCase
{
    private function request(array $server): Request
    {
        return new Request([], [], [], [], [], $server, '');
    }

    protected function tearDown(): void
    {
        unset($_ENV['TRUST_PROXY']);
    }

    public function test_ip_uses_remote_addr_and_ignores_forwarded_header_by_default(): void
    {
        $request = $this->request([
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_FOR' => '8.8.8.8',
            'HTTP_X_REAL_IP' => '9.9.9.9',
        ]);

        $this->assertSame('10.0.0.5', $request->ip());
    }

    public function test_ip_uses_first_valid_forwarded_hop_when_trust_proxy_enabled(): void
    {
        $_ENV['TRUST_PROXY'] = 'true';

        $request = $this->request([
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_FOR' => '8.8.8.8, 10.0.0.1',
        ]);

        $this->assertSame('8.8.8.8', $request->ip());
    }

    public function test_ip_falls_back_to_remote_addr_when_trusted_header_is_invalid(): void
    {
        $_ENV['TRUST_PROXY'] = 'true';

        $request = $this->request([
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_FOR' => 'not-an-ip',
        ]);

        $this->assertSame('10.0.0.5', $request->ip());
    }
}
