<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiAuthenticationTest extends TestCase
{
    public static function guestRequests(): array
    {
        return [
            'missing Accept' => ['/api/v1/business/accounts', []],
            'wildcard' => ['/api/v1/business/accounts', ['Accept' => '*/*']],
            'JSON' => ['/api/v1/business/accounts', ['Accept' => 'application/json']],
            'HTML' => ['/api/v1/me', ['Accept' => 'text/html']],
            'agent' => ['/api/v1/agent/bootstrap', []],
            'worker' => ['/api/v1/worker/accounts', []],
        ];
    }

    #[DataProvider('guestRequests')]
    public function test_guests_receive_a_json_error_without_a_login_redirect(string $path, array $headers): void
    {
        $this->get($path, $headers)
            ->assertUnauthorized()
            ->assertHeaderMissing('Location')
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'unauthenticated');
    }

    public function test_web_session_cannot_replace_worker_credentials(): void
    {
        $this->actingAs(new User, 'web')->get('/api/v1/worker/accounts')
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_authenticated_session_can_log_out_without_accept(): void
    {
        $this->actingAs(new User, 'web')->post('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('success', true);
    }
}
