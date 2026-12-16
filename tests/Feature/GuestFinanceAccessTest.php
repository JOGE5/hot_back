<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Role;
use App\Models\Huesped;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GuestFinanceAccessTest extends TestCase
{
    public function test_anonymous_users_cannot_read_financial_history(): void
    {
        $this->getJson('/api/huesped/pagos')->assertUnauthorized();
        $this->getJson('/api/huesped/consumos')->assertUnauthorized();
    }

    public function test_staff_cannot_read_guest_financial_history(): void
    {
        $user = new User(['estado' => true]);
        $user->setRelation('role', new Role(['nombre' => 'ADMIN']));
        $user->setRelation('huesped', null);
        Sanctum::actingAs($user);
        $this->getJson('/api/huesped/pagos')->assertForbidden();
        $this->getJson('/api/huesped/consumos')->assertForbidden();
    }

    public function test_inactive_guest_cannot_read_financial_history(): void
    {
        $user = new User(['estado' => false]);
        $user->setRelation('role', new Role(['nombre' => 'HUESPED']));
        $user->setRelation('huesped', new Huesped(['estado' => true]));
        Sanctum::actingAs($user);
        $this->getJson('/api/huesped/pagos')->assertForbidden();
        $this->getJson('/api/huesped/consumos')->assertForbidden();
    }

    public function test_recovery_requires_valid_email_and_reset_fields(): void
    {
        $this->postJson('/api/forgot-password', ['email' => 'invalid'])->assertUnprocessable();
        $this->postJson('/api/reset-password', [])->assertUnprocessable();
    }

    public function test_reset_form_is_available(): void
    {
        $this->get('/huesped/restablecer-password/test-token?email=qa%40example.test')
            ->assertOk()->assertSee('Restablecer contraseña');
    }
}
