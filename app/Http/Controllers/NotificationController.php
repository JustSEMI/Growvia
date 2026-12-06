<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AlertEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()
            ->json(AlertEvaluator::payloadFor($request->user()))
            ->header('Cache-Control', 'no-store');
    }

    public function markRead(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->notifications_read_at = now();
        $user->save();

        return response()
            ->json(['unread_count' => 0])
            ->header('Cache-Control', 'no-store');
    }
}
