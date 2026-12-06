<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class DeviceNotification extends Model
{
    protected $fillable = [
        'type',
        'node',
        'severity',
        'title',
        'message',
        'fingerprint',
        'triggered_at',
    ];

    protected function casts(): array
    {
        return [
            'triggered_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<DeviceNotification>  $query
     * @return Builder<DeviceNotification>
     */
    public function scopeUnreadFor(Builder $query, User $user): Builder
    {
        if ($user->notifications_read_at === null) {
            return $query;
        }

        return $query->where('triggered_at', '>', $user->notifications_read_at);
    }

    public static function unreadCountFor(User $user): int
    {
        return self::query()->unreadFor($user)->count();
    }

    public function isReadFor(User $user): bool
    {
        if ($user->notifications_read_at === null) {
            return false;
        }

        return $this->triggered_at !== null
            && $this->triggered_at->lte($user->notifications_read_at);
    }
}
