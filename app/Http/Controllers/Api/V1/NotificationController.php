<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\AlertEvaluator;
use App\Support\MobileInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        MobileInput::validate($request, []);

        return response()
            ->json(AlertEvaluator::payloadFor($request->user()))
            ->header('Cache-Control', 'no-store');
    }

    public function markRead(Request $request): JsonResponse
    {
        MobileInput::validate($request, []);
        $user = $request->user();
        $user->notifications_read_at = now();
        $user->save();

        return response()
            ->json(['unread_count' => 0, 'message' => 'Notifikasi ditandai sudah dibaca.'])
            ->header('Cache-Control', 'no-store');
    }
}
