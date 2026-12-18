<?php

namespace App\Http\Controllers;

use App\Models\AdminAlert;
use App\Services\AdminAlerts\BuildAdminAlertOpsItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffAdminAlertController extends Controller
{
    public function __construct(
        private readonly BuildAdminAlertOpsItem $buildAdminAlertOpsItem,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->integer('page', 1));
        $limit = min(100, max(1, (int) $request->integer('limit', 30)));
        $offset = ($page - 1) * $limit;

        $base = AdminAlert::query()->orderByDesc('id');

        $unreadOnly = $request->boolean('unread');
        if ($unreadOnly) {
            $base->whereNull('read_at');
        }

        $unreadCount = AdminAlert::query()->whereNull('read_at')->count();
        $total = (clone $base)->count();
        $alerts = $base->offset($offset)->limit($limit)->get();

        return response()->json([
            'success' => true,
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'unreadCount' => $unreadCount,
            'alerts' => $alerts
                ->map(fn (AdminAlert $alert): array => $this->buildAdminAlertOpsItem->handle($alert))
                ->values()
                ->all(),
        ]);
    }

    public function markRead(AdminAlert $adminAlert): JsonResponse
    {
        if ($adminAlert->read_at === null) {
            $adminAlert->read_at = now();
            $adminAlert->save();
        }

        return response()->json([
            'success' => true,
            'alert' => $this->buildAdminAlertOpsItem->handle($adminAlert->fresh() ?? $adminAlert),
            'unreadCount' => AdminAlert::query()->whereNull('read_at')->count(),
        ]);
    }

    public function markAllRead(): JsonResponse
    {
        AdminAlert::query()
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'success' => true,
            'unreadCount' => 0,
        ]);
    }
}
