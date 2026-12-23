<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\TestCase;

class LoginRouterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        auth()->logout();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_the_sign_in_page_shows_the_router(): void
    {
        $this->get('/login')->assertOk()->assertSee('subs-router', false);
    }

    public function test_signing_in_welcomes_then_goes_on_with_only_numbers_the_user_may_see(): void
    {
        $this->admin->forceFill(['username' => 'boss', 'password' => 'secret-pass'])->save();
        Livewire::test(Login::class)
            ->fillForm(['username' => 'boss', 'password' => 'secret-pass'])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertDispatched('subs-welcome', fn ($name, $params) => $params['name'] === $this->admin->name
                && collect($params['tiles'])->pluck('label')->contains('مقبوضات اليوم'));
        $this->assertAuthenticatedAs($this->admin);

        auth()->logout();
        $employee = User::factory()->create(['username' => 'emp1', 'password' => 'emp-pass-1', 'is_active' => true]);
        $employee->assignRole('employee');
        $employee->forceFill(['denied_permissions' => ['payments.view']])->save();
        Livewire::test(Login::class)
            ->fillForm(['username' => 'emp1', 'password' => 'emp-pass-1'])
            ->call('authenticate')
            ->assertDispatched('subs-welcome', fn ($name, $params) => ! collect($params['tiles'])->pluck('label')->contains('مقبوضات اليوم')
                && collect($params['tiles'])->pluck('label')->contains('قبضك اليوم'));
    }

    public function test_a_wrong_password_gets_no_welcome(): void
    {
        $this->admin->forceFill(['username' => 'boss', 'password' => 'secret-pass'])->save();
        Livewire::test(Login::class)
            ->fillForm(['username' => 'boss', 'password' => 'wrong'])
            ->call('authenticate')
            ->assertHasFormErrors(['username'])
            ->assertNotDispatched('subs-welcome');
        $this->assertGuest();
    }
}
