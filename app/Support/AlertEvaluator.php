<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\DeviceNotification;
use App\Models\Reading;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Mengevaluasi pembacaan sensor & status node menjadi notifikasi persisten
 * sesuai preferensi admin (`notif_pompa`, `notif_tandon`, `notif_offline`).
 */
final class AlertEvaluator
{
    private static ?bool $tableReady = null;

    public static function evaluate(): void
    {
        if (! self::hasTable()) {
            return;
        }

        $settings = array_replace(
            SettingRules::DEFAULTS,
            Setting::query()
                ->whereIn('key', [
                    'notif_pompa',
                    'notif_tandon',
                    'notif_offline',
                    'tank_min',
                    'update_interval',
                ])
                ->pluck('value', 'key')
                ->all(),
        );

        self::evaluatePumpChange($settings['notif_pompa'] === '1');
        self::evaluateLowTank($settings['notif_tandon'] === '1', (float) $settings['tank_min']);
        self::evaluateOfflineNodes(
            $settings['notif_offline'] === '1',
            max(90, ((int) $settings['update_interval']) * 4),
        );
    }

    /**
     * @return array{
     *     data: list<array<string, mixed>>,
     *     unread_count: int,
     *     triggers: array<string, bool>
     * }
     */
    public static function payloadFor(User $user, int $limit = 30): array
    {
        self::evaluate();

        $settings = array_replace(
            SettingRules::DEFAULTS,
            Setting::query()
                ->whereIn('key', ['notif_pompa', 'notif_tandon', 'notif_offline'])
                ->pluck('value', 'key')
                ->all(),
        );

        if (! self::hasTable()) {
            return [
                'data' => [],
                'unread_count' => 0,
                'triggers' => [
                    'notif_pompa' => $settings['notif_pompa'] === '1',
                    'notif_tandon' => $settings['notif_tandon'] === '1',
                    'notif_offline' => $settings['notif_offline'] === '1',
                ],
            ];
        }

        $items = DeviceNotification::query()
            ->latest('triggered_at')
            ->latest('id')
            ->limit($limit)
            ->get();

        return [
            'data' => $items->map(fn (DeviceNotification $item): array => [
                'id' => $item->id,
                'type' => $item->type,
                'node' => $item->node,
                'severity' => $item->severity,
                'title' => $item->title,
                'message' => $item->message,
                'read' => $item->isReadFor($user),
                'triggered_at' => $item->triggered_at?->toIso8601ZuluString(),
            ])->all(),
            'unread_count' => DeviceNotification::unreadCountFor($user),
            'triggers' => [
                'notif_pompa' => $settings['notif_pompa'] === '1',
                'notif_tandon' => $settings['notif_tandon'] === '1',
                'notif_offline' => $settings['notif_offline'] === '1',
            ],
        ];
    }

    private static function hasTable(): bool
    {
        if (self::$tableReady !== true) {
            self::$tableReady = Schema::hasTable('device_notifications');
        }

        return self::$tableReady;
    }

    public static function resetTableCache(): void
    {
        self::$tableReady = null;
    }

    private static function evaluatePumpChange(bool $enabled): void
    {
        if (! $enabled) {
            return;
        }

        $recent = Reading::query()
            ->where('node', 'node2')
            ->where('metric', 'pump')
            ->latest('recorded_at')
            ->latest('id')
            ->limit(2)
            ->get();

        if ($recent->count() < 2) {
            return;
        }

        $latest = $recent->get(0);
        $previous = $recent->get(1);
        $isOn = $latest->value >= 0.5;
        $wasOn = $previous->value >= 0.5;
        if ($isOn === $wasOn) {
            return;
        }

        $fingerprint = 'pump:node2:'.$latest->recorded_at->timestamp.':'.($isOn ? '1' : '0');
        $soil = Reading::query()
            ->where('node', 'node2')
            ->where('metric', 'soil_moisture')
            ->latest('recorded_at')
            ->latest('id')
            ->value('value');

        $detail = $soil !== null ? sprintf(' (Tanah %.1f%%)', (float) $soil) : '';

        self::recordOnce([
            'type' => 'pump',
            'node' => 'node2',
            'severity' => $isOn ? 'info' : 'success',
            'title' => $isOn ? 'Pompa menyala' : 'Pompa berhenti',
            'message' => $isOn
                ? 'Pompa irigasi Device 2 aktif menyiram'.$detail.'.'
                : 'Pompa irigasi Device 2 berhenti menyiram'.$detail.'.',
            'fingerprint' => $fingerprint,
            'triggered_at' => $latest->recorded_at,
        ]);
    }

    private static function evaluateLowTank(bool $enabled, float $tankMin): void
    {
        if (! $enabled) {
            return;
        }

        $latest = Reading::query()
            ->where('node', 'node2')
            ->where('metric', 'water_level')
            ->latest('recorded_at')
            ->latest('id')
            ->first();

        if ($latest === null || $latest->value >= $tankMin) {
            return;
        }

        $lastAlert = DeviceNotification::query()
            ->where('type', 'tank')
            ->where('node', 'node2')
            ->latest('triggered_at')
            ->latest('id')
            ->first();

        if ($lastAlert !== null) {
            $recoveredSince = Reading::query()
                ->where('node', 'node2')
                ->where('metric', 'water_level')
                ->where('recorded_at', '>', $lastAlert->triggered_at)
                ->where('value', '>=', $tankMin)
                ->exists();

            if (! $recoveredSince) {
                return;
            }
        }

        self::recordOnce([
            'type' => 'tank',
            'node' => 'node2',
            'severity' => 'warning',
            'title' => 'Air tandon rendah',
            'message' => sprintf(
                'Level air tandon Device 2 turun ke %.1f%% (batas minimum %.0f%%).',
                $latest->value,
                $tankMin,
            ),
            'fingerprint' => 'tank:node2:'.$latest->recorded_at->timestamp,
            'triggered_at' => $latest->recorded_at,
        ]);
    }

    private static function evaluateOfflineNodes(bool $enabled, int $graceSeconds): void
    {
        if (! $enabled) {
            return;
        }

        $cutoff = now()->subSeconds($graceSeconds);
        $names = ['node1' => 'Device 1', 'node2' => 'Device 2'];

        foreach ($names as $node => $label) {
            $lastRecorded = Reading::query()
                ->where('node', $node)
                ->max('recorded_at');

            if ($lastRecorded === null) {
                continue;
            }

            $lastAt = Carbon::parse($lastRecorded);
            if ($lastAt->gte($cutoff)) {
                continue;
            }

            $lastAlert = DeviceNotification::query()
                ->where('type', 'offline')
                ->where('node', $node)
                ->latest('triggered_at')
                ->latest('id')
                ->first();

            if ($lastAlert !== null && $lastAt->lte($lastAlert->triggered_at)) {
                continue;
            }

            $minutes = max(1, (int) round(abs($lastAt->diffInSeconds(now())) / 60));

            self::recordOnce([
                'type' => 'offline',
                'node' => $node,
                'severity' => 'danger',
                'title' => $label.' tidak terhubung',
                'message' => sprintf(
                    '%s belum mengirim data sensor selama %d menit terakhir.',
                    $label,
                    $minutes,
                ),
                'fingerprint' => 'offline:'.$node.':'.$lastAt->timestamp,
                'triggered_at' => now(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function recordOnce(array $attributes): void
    {
        try {
            DeviceNotification::query()->firstOrCreate(
                ['fingerprint' => $attributes['fingerprint']],
                $attributes,
            );
        } catch (QueryException $exception) {
            // Abaikan tabrakan unik bila proses poller dan listener berjalan bersamaan.
            if (! str_contains(strtolower($exception->getMessage()), 'unique')) {
                throw $exception;
            }
        }
    }
}
