<?php

namespace App\Livewire\Shared\Layout;

use App\Models\Battery\BatteryProduct;
use App\Models\Retail\RetailProduct;
use App\Models\Shared\UserActivityLog;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

class NotificationBell extends Component
{
    public string $module = 'retail';

    public string $tab = 'stock';

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['stock', 'activity'], true) ? $tab : 'stock';
    }

    public function render()
    {
        $isBattery = $this->module === 'battery';
        // Bumped to v2 so stale serialized Eloquent\Collection payloads in DB cache are cleanly bypassed.
        $cacheKey = $isBattery ? 'marss.notif.low_stock.v2.battery' : 'marss.notif.low_stock.v2.retail';

        // NEW-32 + Laravel 13 cache safety: store strictly plain PHP arrays & scalars (serializable_classes => false).
        $stockAlert = Cache::remember($cacheKey, 30, static function () use ($isBattery): array {
            $qtyExpr = "CAST(COALESCE(NULLIF(TRIM(quantity), ''), '0') AS SIGNED)";
            $query = $isBattery ? BatteryProduct::query() : RetailProduct::query();

            $items = (clone $query)
                ->whereRaw("{$qtyExpr} < 10")
                ->orderByRaw("{$qtyExpr} ASC")
                ->limit(10)
                ->get(['id', 'product_name', 'quantity'])
                ->map(static fn ($p): array => [
                    'id' => (int) $p->id,
                    'product_name' => (string) $p->product_name,
                    'quantity' => (int) round((float) ($p->quantity ?? 0)),
                ])
                ->values()
                ->all();

            $count = (int) (clone $query)
                ->whereRaw("{$qtyExpr} < 10")
                ->count();

            return ['items' => $items, 'count' => $count];
        });

        $lowStockItems = is_array($stockAlert['items'] ?? null) ? $stockAlert['items'] : [];
        $lowStockCount = (int) ($stockAlert['count'] ?? 0);

        $canSeeActivity = auth()->user()?->isDeveloper() ?? false;
        $recentLogs = $canSeeActivity
            ? UserActivityLog::query()->orderByDesc('id')->limit(8)->get()
            : collect();

        return view('livewire.shared.layout.notification-bell', [
            'isBattery' => $isBattery,
            'lowStockItems' => $lowStockItems,
            'lowStockCount' => $lowStockCount,
            'canSeeActivity' => $canSeeActivity,
            'recentLogs' => $recentLogs,
        ]);
    }
}
