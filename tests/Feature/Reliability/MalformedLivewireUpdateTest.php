<?php

namespace Tests\Feature\Reliability;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Livewire\Component;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Mockery;
use Tests\TestCase;

/**
 * Production alert 2027-01-02: "TypeError on POST /livewire-…/update —
 * Filament\Notifications\Collection::fromLivewire(): Argument #1
 * ($notification) must be of type array, int given", from a signed-out
 * request. Bad update data must get Livewire's 419, never a 500 or an alert.
 */
class MalformedLivewireUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function snapshotWith(string $html, callable $accept): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        foreach ($matches[1] as $raw) {
            $json = html_entity_decode($raw, ENT_QUOTES);
            if ($accept(json_decode($json, true) ?? [])) {
                return $json;
            }
        }

        $this->fail('Expected a real Livewire component snapshot on the page.');
    }

    private function notificationsSnapshot(): string
    {
        $html = $this->get(route('filament.admin.auth.login'))->assertOk()->getContent();

        return $this->snapshotWith($html, fn (array $s) => array_key_exists('notifications', $s['data'] ?? [])
            && array_key_exists('isFilamentNotificationsComponent', $s['data'] ?? []));
    }

    private function update(string $snapshot, array $updates, array $calls = [])
    {
        return $this->postJson(app(HandleRequests::class)->getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot, 'updates' => $updates, 'calls' => $calls,
        ]]], ['X-Livewire' => 'true']);
    }

    public function test_numbers_sent_for_the_notifications_list_get_419_not_500(): void
    {
        $snapshot = $this->notificationsSnapshot();

        foreach ([['notifications' => [1]], ['notifications' => ['abc' => 5, 'def' => 6]]] as $updates) {
            $this->update($snapshot, $updates)
                ->assertStatus(419)
                ->assertJsonPath('message', 'This page is out of date. Refresh the page and try again.')
                ->assertJsonMissingPath('components');
        }
        $this->assertGuest();
    }

    public function test_the_rejected_update_is_not_reported_as_a_crash(): void
    {
        $snapshot = $this->notificationsSnapshot();
        Log::spy();

        $this->update($snapshot, ['notifications' => [1]])->assertStatus(419);

        Log::shouldHaveReceived('warning')->with('Rejected a Livewire update whose data did not fit the property type.')->once();
        Log::shouldNotHaveReceived('log', [Mockery::any(), Mockery::pattern('/must be of type array/'), Mockery::any()]);
        Log::shouldNotHaveReceived('error', [Mockery::pattern('/must be of type array/'), Mockery::any()]);
    }

    public function test_a_valid_notifications_update_still_works(): void
    {
        $snapshot = $this->notificationsSnapshot();

        $this->update($snapshot, ['notifications' => []])->assertOk();
    }

    public function test_a_type_error_inside_a_component_method_is_still_a_real_error(): void
    {
        Livewire::component('malformed-update-test-probe', MalformedUpdateTestProbe::class);
        Route::middleware('web')->get('/_test/malformed-update-probe', fn () => Livewire::mount('malformed-update-test-probe'));
        $html = $this->get('/_test/malformed-update-probe')->assertOk()->getContent();
        $snapshot = $this->snapshotWith($html, fn (array $s) => ($s['memo']['name'] ?? null) === 'malformed-update-test-probe');

        $this->update($snapshot, [], [['path' => '', 'method' => 'explode', 'params' => []]])->assertStatus(500);
    }
}

class MalformedUpdateTestProbe extends Component
{
    public function explode(): void
    {
        (fn (array $value) => $value)(1);
    }

    public function render(): string
    {
        return '<div>Fixture component</div>';
    }
}
