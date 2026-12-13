<?php

namespace Tests\Feature\Access;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Tests\TestCase;

/**
 * Public registration is switched off (decision D-006, plan section 9).
 */
class RegistrationIsOffTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_registration_addresses_are_gone(): void
    {
        $this->assertFalse(Features::enabled(Features::registration()));
        $this->assertFalse(Route::has('register'));
        $this->assertFalse(Route::has('register.store'));

        $this->get('/register')->assertNotFound();

        $this->post('/register', [
            'name' => 'Someone',
            'email' => 'someone@example.com',
            'password' => 'a-good-password',
            'password_confirmation' => 'a-good-password',
        ])->assertNotFound();

        $this->assertSame(0, User::query()->count());
        $this->assertGuest();
    }
}
