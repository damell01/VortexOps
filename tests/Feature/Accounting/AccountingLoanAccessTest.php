<?php

namespace Tests\Feature\Accounting;

use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Business;
use App\Models\Streamer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccountingLoanAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_guests_and_other_roles_cannot_open_the_report_or_download(): void
    {
        $this->get(route('accounting.loans'))->assertRedirect(route('filament.admin.auth.login'));
        $this->get(route('accounting.loans.download'))->assertRedirect(route('filament.admin.auth.login'));

        $this->actingAs(User::factory()->create())->get(route('accounting.loans'))->assertForbidden();
        $this->get(route('accounting.loans.download'))->assertForbidden();
    }

    public function test_accounting_landing_and_mutation_boundaries_apply_even_with_an_admin_role(): void
    {
        $user = $this->accountant();
        $user->assignRole(Role::findOrCreate('admin', 'web'));

        $this->get('/admin')->assertRedirect(route('filament.admin.pages.accounting-reports', ['report'=>'profit']));
        $this->get(route('filament.admin.pages.accounting-reports', ['report'=>'loans']))->assertOk();
        $this->get(route('app-version'))->assertOk();
        $this->get(route('pwa.unread-count'))->assertOk()->assertJson(['count' => 0]);
        $runtime = collect(app('router')->getRoutes()->getRoutes())->first(fn ($route) => in_array('GET', $route->methods(), true) && preg_match('~(?:^|/)livewire(?:\.min)?\.js$~', $route->uri()));
        $this->assertNotNull($runtime);
        $this->get('/'.$runtime->uri())->assertOk();
        $this->get('/admin/users')->assertForbidden();
        $this->get(route('inline-asset', ['file' => str_repeat('a', 32).'.js']))->assertForbidden();
        $this->post(route('admin.timezone.update'), ['timezone' => 'America/Chicago'])->assertForbidden();
        $this->post(app(HandleRequests::class)->getUpdateUri(), ['components' => []])->assertForbidden();
        $this->post(route('filament.admin.auth.logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_page_and_csv_apply_the_same_business_and_payment_date_filters(): void
    {
        $actual = Business::create(['name' => 'Assigned Business']);
        $second = Business::create(['name' => 'Second Assignment']);
        $foreign = Business::create(['name' => 'Outside Business']);
        $this->loan($actual, 'Allowed streamer', '=2+2');
        $this->loan($second, 'Second streamer', 'Second advance');
        $this->loan($foreign, 'Outside streamer', 'Outside advance');
        $this->loan(null, 'Unassigned streamer', 'Unassigned advance');
        $this->accountant()->accountingBusinesses()->attach([$actual->id, $second->id]);

        $filters = ['business' => $actual->id, 'from' => '2026-11-24', 'until' => '2026-11-30'];
        $response = $this->followingRedirects()->get(route('accounting.loans', $filters));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $response->assertOk()
            ->assertSee('Allowed streamer')
            ->assertSee('12.34')
            ->assertDontSee('22.22')
            ->assertDontSee('Second streamer')
            ->assertDontSee('Outside Business')
            ->assertDontSee('Outside streamer')
            ->assertDontSee('Unassigned streamer');

        $download = $this->get(route('accounting.loans.download', $filters))->assertOk()
            ->assertDownload('accounting-loans-2026-11-24-to-2026-11-30.csv');
        $csv = $download->streamedContent();
        $this->assertStringContainsString('Allowed streamer', $csv);
        $this->assertStringContainsString(",'=2+2,", $csv);
        $this->assertStringContainsString('12.34', $csv);
        foreach (['22.22', 'Second streamer', 'Outside streamer', 'Unassigned streamer'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $csv);
        }

        $this->get(route('filament.admin.pages.accounting-reports', ['report'=>'loans','business'=>$foreign->id] + $filters))->assertStatus(422);
        foreach (['accounting.loans.download'] as $route) {
            $this->get(route($route, ['business' => $foreign->id] + $filters))
                ->assertRedirect(route('accounting.loans'))
                ->assertSessionHasErrors('business');
        }

        $this->get(route('accounting.loans.download', ['from' => '2026-12-01'] + $filters))
            ->assertRedirect(route('accounting.loans'))
            ->assertSessionHasErrors('until');
    }

    public function test_empty_or_revoked_scope_discloses_no_loan_information(): void
    {
        $business = Business::create(['name' => 'Business']);
        $this->loan($business, 'Scoped streamer', 'Advance');
        $accountant = $this->accountant();
        $accountant->accountingBusinesses()->attach($business);
        $this->followingRedirects()->get(route('accounting.loans'))->assertOk()->assertSee('Scoped streamer');

        $accountant->accountingBusinesses()->detach();
        $this->followingRedirects()->get(route('accounting.loans'))->assertOk()->assertSee('No businesses are assigned')->assertDontSee('Scoped streamer');
        $this->get(route('accounting.loans.download'))->assertForbidden();
    }

    public function test_owner_can_provision_accounting_access_from_users(): void
    {
        config(['app.owner_email' => 'owner@example.com']);
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $target = User::factory()->create();
        $business = Business::create(['name' => 'Business']);
        $role = Role::findByName(User::ACCOUNTING_ROLE, 'web');

        Livewire::actingAs($owner);
        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->fillForm(['roles' => [$role->id]])
            ->fillForm(['accountingBusinesses' => [$business->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($target->fresh()->isAccounting());
        $this->assertEquals([$business->id], $target->accountingBusinesses()->pluck('businesses.id')->all());
    }

    public function test_non_owner_cannot_grant_accounting_access_from_users(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $target = User::factory()->create();
        $business = Business::create(['name' => 'Business']);
        $role = Role::findByName(User::ACCOUNTING_ROLE, 'web');

        Livewire::actingAs($admin);
        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->fillForm(['roles' => [$role->id], 'accountingBusinesses' => [$business->id]])
            ->call('save');

        $this->assertFalse($target->fresh()->isAccounting());
        $this->assertFalse($target->accountingBusinesses()->exists());
    }

    private function accountant(): User
    {
        $user = User::factory()->create();
        $user->assignRole(User::ACCOUNTING_ROLE);
        $this->actingAs($user);

        return $user;
    }

    private function loan(?Business $business, string $name, string $label): void
    {
        $streamer = Streamer::create([
            'name' => $name,
            'status' => 'active',
            'business_id' => $business?->id,
        ]);
        $loan = $streamer->loans()->create([
            'label' => $label,
            'original_amount' => 100,
            'weekly_repayment' => 10,
            'remaining_balance' => 100,
        ]);
        $loan->recordManualPayment(12.34, '2026-11-24');
        $loan->recordManualPayment(22.22, '2026-12-01');
    }
}
