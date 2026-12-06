<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_cannot_access_admin_dashboard(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertForbidden();
    }

    public function test_user_can_access_petani_pages(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('petani.dashboard'))->assertOk();
        $this->actingAs($user)->get(route('petani.node1'))->assertOk();
        $this->actingAs($user)->get(route('petani.node2'))->assertOk();
        $this->actingAs($user)->get(route('petani.edukasi'))
            ->assertOk()
            ->assertSee('Panduan Cabai Rawit.')
            ->assertSee('SNI 4480:2016')
            ->assertSee('Kelas Mutu &amp; Ukuran SNI 4480:2016', false)
            ->assertSee('Keamanan Pangan, Kemasan &amp; Admin', false);
    }

    public function test_admin_can_access_both_panels(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Node 1 (iklim)', false)
            ->assertSee('Node 2 (tanah &amp; air)', false)
            ->assertSee('Menunggu data', false)
            ->assertDontSee('Mock');
        $this->actingAs($admin)->get(route('petani.dashboard'))->assertOk();
    }
}
