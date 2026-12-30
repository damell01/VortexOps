<?php

namespace Tests\Feature\Reliability;

use App\Filament\Pages\Auth\Login;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Livewire\Component;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Tests\TestCase;

class StaleLoginPaginationUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function snapshot(string $html, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        foreach ($matches[1] as $raw) {
            $json = html_entity_decode($raw, ENT_QUOTES);
            if ((json_decode($json, true)['memo']['name'] ?? null) === $component) {
                return $json;
            }
        }

        $this->fail('Expected a real Livewire component snapshot on the page.');
    }

    private function loginSnapshot(): string
    {
        return $this->snapshot($this->get(route('filament.admin.auth.login'))->assertOk()->getContent(), Login::class);
    }

    private function update(string $snapshot, array $updates, array $calls = [], array $headers = ['X-Livewire' => 'true'])
    {
        return $this->postJson(app(HandleRequests::class)->getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot, 'updates' => $updates, 'calls' => $calls,
        ]]], $headers);
    }

    public function test_signed_login_pagination_update_is_rejected_with_recovery_signal(): void
    {
        $snapshot = $this->loginSnapshot();

        foreach ([['paginators.page' => 2], ['paginators' => ['page' => 2]]] as $updates) {
            $this->update($snapshot, $updates)->assertStatus(409)
                ->assertHeader('X-Vortex-Reload-Login', '1')
                ->assertJsonPath('message', 'This sign-in page is out of date. Refresh the page and try again.')
                ->assertJsonMissingPath('components');
            $this->assertGuest();
        }
    }

    public function test_other_public_property_and_mixed_calls_are_not_treated_as_recovery(): void
    {
        $snapshot = $this->loginSnapshot();
        $this->update($snapshot, ['unexpected_field' => 2])->assertStatus(500)
            ->assertHeaderMissing('X-Vortex-Reload-Login');

        $this->update($snapshot, ['paginators.page' => 2, 'data.email' => 'test@example.test'])->assertStatus(500)
            ->assertHeaderMissing('X-Vortex-Reload-Login');

        $this->update($snapshot, ['paginators.page' => 2], [['path' => '', 'method' => 'authenticate', 'params' => []]])
            ->assertStatus(500)->assertHeaderMissing('X-Vortex-Reload-Login');

        $this->assertGuest();
    }

    public function test_tampered_snapshot_and_missing_livewire_header_stay_rejected(): void
    {
        $snapshot = $this->loginSnapshot();
        $bad = json_decode($snapshot, true);
        $bad['checksum'] = str_repeat('0', 64);
        $response = $this->update(json_encode($bad), ['paginators.page' => 2]);
        $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $response->assertHeaderMissing('X-Vortex-Reload-Login');

        $this->update($snapshot, ['paginators.page' => 2], headers: [])->assertNotFound()
            ->assertHeaderMissing('X-Vortex-Reload-Login');
        $this->assertGuest();
    }

    public function test_another_components_unknown_paginator_is_not_masked(): void
    {
        Livewire::component('stale-login-test-probe', StaleLoginTestProbe::class);
        Route::middleware('web')->get('/_test/stale-login-probe', fn () => Livewire::mount('stale-login-test-probe'));
        $snapshot = $this->snapshot($this->get('/_test/stale-login-probe')->assertOk()->getContent(), 'stale-login-test-probe');

        $this->update($snapshot, ['paginators.page' => 2])->assertStatus(500)
            ->assertHeaderMissing('X-Vortex-Reload-Login');
    }

    public function test_normal_sign_in_with_valid_fixture_credentials_still_works(): void
    {
        $password = 'Fixture-only-password-123!';
        $user = User::factory()->create(['password' => Hash::make($password)]);
        $snapshot = $this->loginSnapshot();

        $this->update($snapshot, [
            'data.email' => $user->email,
            'data.password' => $password,
            'data.remember' => false,
        ], [['path' => '', 'method' => 'authenticate', 'params' => []]])
            ->assertOk()->assertHeaderMissing('X-Vortex-Reload-Login');

        $this->assertAuthenticatedAs($user);
    }
}

class StaleLoginTestProbe extends Component
{
    public function render(): string
    {
        return '<div>Fixture component</div>';
    }
}
