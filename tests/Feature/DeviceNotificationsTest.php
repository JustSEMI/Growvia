<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DeviceNotification;
use App\Models\Reading;
use App\Models\Setting;
use App\Models\User;
use App\Support\AlertEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_evaluator_generates_deduplicated_pump_tank_and_offline_alerts(): void
    {
        Setting::query()->create(['key' => 'notif_pompa', 'value' => '1']);
        Setting::query()->create(['key' => 'notif_tandon', 'value' => '1']);
        Setting::query()->create(['key' => 'notif_offline', 'value' => '1']);
        Setting::query()->create(['key' => 'tank_min', 'value' => '25']);
        Setting::query()->create(['key' => 'update_interval', 'value' => '15']);

        // Pompa berubah dari 0 -> 1 pada node2.
        Reading::query()->create([
            'node' => 'node2',
            'metric' => 'pump',
            'value' => 0,
            'unit' => 'state',
            'recorded_at' => now()->subSeconds(30),
        ]);
        Reading::query()->create([
            'node' => 'node2',
            'metric' => 'pump',
            'value' => 1,
            'unit' => 'state',
            'recorded_at' => now()->subSeconds(10),
        ]);
        Reading::query()->create([
            'node' => 'node2',
            'metric' => 'soil_moisture',
            'value' => 18.5,
            'unit' => '%',
            'recorded_at' => now()->subSeconds(10),
        ]);

        // Level air tandon turun di bawah 25%.
        Reading::query()->create([
            'node' => 'node2',
            'metric' => 'water_level',
            'value' => 14.0,
            'unit' => '%',
            'recorded_at' => now()->subSeconds(10),
        ]);

        // Device 1 sudah lama tidak mengirim data (offline > 90 detik).
        Reading::query()->create([
            'node' => 'node1',
            'metric' => 'temperature',
            'value' => 29.0,
            'unit' => '°C',
            'recorded_at' => now()->subMinutes(10),
        ]);

        AlertEvaluator::evaluate();
        AlertEvaluator::evaluate();

        $all = DeviceNotification::query()->orderBy('id')->get();
        $this->assertCount(3, $all);
        $this->assertSame(['pump', 'tank', 'offline'], $all->pluck('type')->all());
        $this->assertSame('Pompa menyala', $all[0]->title);
        $this->assertStringContainsString('Tanah 18.5%', $all[0]->message);
        $this->assertSame('Air tandon rendah', $all[1]->title);
        $this->assertSame('Device 1 tidak terhubung', $all[2]->title);

        // Tandon tetap rendah tanpa pemulihan tidak boleh memicu duplikat.
        Reading::query()->create([
            'node' => 'node2',
            'metric' => 'water_level',
            'value' => 12.0,
            'unit' => '%',
            'recorded_at' => now()->subSeconds(5),
        ]);
        AlertEvaluator::evaluate();
        $this->assertSame(1, DeviceNotification::query()->where('type', 'tank')->count());

        // Pulih di atas ambang lalu turun lagi memicu notifikasi baru.
        Reading::query()->create([
            'node' => 'node2',
            'metric' => 'water_level',
            'value' => 60.0,
            'unit' => '%',
            'recorded_at' => now()->subSeconds(2),
        ]);
        Reading::query()->create([
            'node' => 'node2',
            'metric' => 'water_level',
            'value' => 10.0,
            'unit' => '%',
            'recorded_at' => now(),
        ]);
        AlertEvaluator::evaluate();
        $this->assertSame(2, DeviceNotification::query()->where('type', 'tank')->count());
    }

    public function test_evaluator_respects_disabled_trigger_settings(): void
    {
        Setting::query()->create(['key' => 'notif_pompa', 'value' => '0']);
        Setting::query()->create(['key' => 'notif_tandon', 'value' => '0']);
        Setting::query()->create(['key' => 'notif_offline', 'value' => '0']);

        Reading::query()->create([
            'node' => 'node2',
            'metric' => 'pump',
            'value' => 0,
            'unit' => 'state',
            'recorded_at' => now()->subMinutes(5),
        ]);
        Reading::query()->create([
            'node' => 'node2',
            'metric' => 'pump',
            'value' => 1,
            'unit' => 'state',
            'recorded_at' => now()->subMinutes(4),
        ]);
        Reading::query()->create([
            'node' => 'node2',
            'metric' => 'water_level',
            'value' => 5.0,
            'unit' => '%',
            'recorded_at' => now()->subMinutes(4),
        ]);

        AlertEvaluator::evaluate();
        $this->assertCount(0, DeviceNotification::all());
    }

    public function test_web_and_mobile_endpoints_list_alerts_and_mark_them_read(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-mobile')->plainTextToken;

        DeviceNotification::query()->create([
            'type' => 'pump',
            'node' => 'node2',
            'severity' => 'info',
            'title' => 'Pompa menyala',
            'message' => 'Pompa irigasi Device 2 aktif menyiram.',
            'fingerprint' => 'pump:node2:100:1',
            'triggered_at' => now()->subMinute(),
        ]);

        $this->getJson('/api/v1/notifications')->assertUnauthorized();

        $apiRes = $this->withToken($token)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.title', 'Pompa menyala')
            ->assertJsonPath('data.0.read', false)
            ->assertJsonPath('triggers.notif_pompa', true);

        $this->assertNotEmpty($apiRes->json('data.0.triggered_at'));

        $this->withToken($token)
            ->postJson('/api/v1/notifications/read')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        $this->withToken($token)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 0)
            ->assertJsonPath('data.0.read', true);

        $user->refresh();

        DeviceNotification::query()->create([
            'type' => 'tank',
            'node' => 'node2',
            'severity' => 'warning',
            'title' => 'Air tandon rendah',
            'message' => 'Level air tandon Device 2 turun ke 12.0%.',
            'fingerprint' => 'tank:node2:200',
            'triggered_at' => now()->addMinute(),
        ]);

        $this->actingAs($user)
            ->getJson('/notifikasi')
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        $this->actingAs($user)
            ->postJson('/notifikasi/dibaca')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        $this->actingAs($user)
            ->getJson('/pengaturan')
            ->assertForbidden();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)
            ->get('/pengaturan')
            ->assertOk()
            ->assertSee('Aktif')
            ->assertDontSee('Belum aktif');
    }
}
