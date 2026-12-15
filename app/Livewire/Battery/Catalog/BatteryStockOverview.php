<?php

namespace App\Livewire\Battery\Catalog;

use App\Livewire\Concerns\AuthorizesActions;
use App\Models\Battery\BatteryProduct;
use App\Services\Battery\BatteryStockService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Title('Battery Stock Overview')]
class BatteryStockOverview extends Component
{
    use AuthorizesActions;
    use WithPagination;

    public string $tab = 'all';

    public string $search = '';

    public string $sort = 'category_asc';

    public int $perPage = 15;

    public bool $showAdjustModal = false;

    #[Locked]
    public ?int $adjustProductId = null;

    public string $adjustProductName = '';

    public int $adjustCurrentStock = 0;

    public string $adjustUnitName = 'Pcs';

    public int $adjustQuantity = 0;

    public string $adjustReason = 'Physical Inventory Recount';

    public bool $showImageModal = false;

    public ?string $viewingImageUrl = null;

    public ?string $viewingImageTitle = null;

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingPerPage(): void
    {
        $this->resetPage();
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['all', 'out', 'low', 'available'], true) ? $tab : 'all';
        $this->resetPage();
    }

    public function setSort(string $sort): void
    {
        $this->sort = in_array($sort, ['category_asc', 'name_asc', 'name_desc', 'stock_asc', 'stock_desc', 'default'], true) ? $sort : 'category_asc';
        $this->resetPage();
    }

    public function openAdjust(int $id): void
    {
        $this->authorizePermission('stock_overview');
        $p = BatteryProduct::with('unit')->findOrFail($id);
        $this->adjustProductId = $p->id;
        $this->adjustProductName = (string) $p->product_name;
        $this->adjustCurrentStock = (int) round((float) ($p->quantity ?? 0));
        $this->adjustUnitName = (string) ($p->unit?->unit_name ?: 'Pcs');
        $this->adjustQuantity = $this->adjustCurrentStock;
        $this->adjustReason = 'Physical Inventory Recount';
        $this->showAdjustModal = true;
    }

    public function openImageModal(string $url, string $title = 'Product Preview'): void
    {
        $this->viewingImageUrl = $url;
        $this->viewingImageTitle = $title;
        $this->showImageModal = true;
    }

    public function submitAdjust(BatteryStockService $service): void
    {
        $this->authorizePermission('stock_overview');

        try {
            $service->manualAdjust(
                (int) $this->adjustProductId,
                (int) $this->adjustQuantity,
                $this->adjustReason ?: 'Physical Inventory Recount',
            );
            $this->showAdjustModal = false;
            $this->dispatch('toast', type: 'success', message: "Battery stock updated for '{$this->adjustProductName}'!");
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        }
    }

    public function closeModal(): void
    {
        $this->showAdjustModal = false;
        $this->showImageModal = false;
        $this->viewingImageUrl = null;
    }

    public function render(BatteryStockService $service)
    {
        $query = BatteryProduct::query()
            ->select('battery_products.*')
            ->leftJoin('battery_categories', 'battery_categories.id', '=', 'battery_products.category_id')
            ->with(['brand', 'category', 'unit']);

        if ($this->tab === 'out') {
            $query->whereRaw('CAST(COALESCE(battery_products.quantity, 0) AS SIGNED) <= 0');
        } elseif ($this->tab === 'low') {
            $query->whereRaw('CAST(COALESCE(battery_products.quantity, 0) AS SIGNED) > 0 AND CAST(COALESCE(battery_products.quantity, 0) AS SIGNED) <= 5');
        } elseif ($this->tab === 'available') {
            $query->whereRaw('CAST(COALESCE(battery_products.quantity, 0) AS SIGNED) > 5');
        }

        if (trim($this->search) !== '') {
            $term = '%'.trim($this->search).'%';
            $query->where(function ($q) use ($term) {
                $q->where('battery_products.product_name', 'like', $term)
                    ->orWhere('battery_products.product_code', 'like', $term)
                    ->orWhere('battery_categories.name', 'like', $term);
            });
        }

        match ($this->sort) {
            'name_asc' => $query->orderBy('battery_products.product_name', 'asc'),
            'name_desc' => $query->orderBy('battery_products.product_name', 'desc'),
            'stock_asc' => $query->orderByRaw('CAST(COALESCE(battery_products.quantity, 0) AS SIGNED) ASC'),
            'stock_desc' => $query->orderByRaw('CAST(COALESCE(battery_products.quantity, 0) AS SIGNED) DESC'),
            'default' => $query->orderByDesc('battery_products.id'),
            default => $query->orderByRaw("COALESCE(battery_categories.name, 'ZZZ') ASC")->orderBy('battery_products.product_name', 'asc'),
        };

        $canViewProfit = (bool) Auth::user()?->canViewProfit();
        $filteredAll = (clone $query)->get();
        $filteredTotalQty = (int) $filteredAll->sum(fn ($p) => (int) round((float) ($p->quantity ?? 0)));
        $filteredTotalCost = $canViewProfit
            ? (float) $filteredAll->sum(fn ($p) => (float) ($p->cost_price ?? 0) * (float) ($p->quantity ?? 0))
            : 0.0;
        $filteredTotalSell = (float) $filteredAll->sum(fn ($p) => (float) ($p->sell_price ?? 0) * (float) ($p->quantity ?? 0));

        $exportRows = $filteredAll->map(function ($p) use ($canViewProfit) {
            $qty = (int) round((float) ($p->quantity ?? 0));
            $codes = $p->decodedCodes();

            $row = [
                'name' => (string) ($p->product_name ?: '-'),
                'barcode' => ! empty($codes) ? implode(', ', $codes) : 'N/A',
                'category' => (string) ($p->category?->name ?: 'N/A'),
                'qty' => $qty,
                'unit' => (string) ($p->unit?->unit_name ?: 'Pcs'),
                'sell' => (float) ($p->sell_price ?? 0),
                'status' => $qty <= 0 ? 'Out of Stock' : ($qty <= 5 ? 'Low Stock' : 'Available'),
            ];
            if ($canViewProfit) {
                $row['cost'] = (float) ($p->cost_price ?? 0);
            }

            return $row;
        })->values()->all();

        $summary = $service->summaryMetrics();
        if (! $canViewProfit) {
            foreach (['cost_value', 'total_cost_value', 'total_stock_cost'] as $costKey) {
                if (isset($summary[$costKey])) {
                    $summary[$costKey] = '0.00';
                }
            }
        }

        return view('livewire.battery.catalog.battery-stock-overview', [
            'summary' => $summary,
            'products' => $query->paginate($this->perPage),
            'filteredTotalQty' => $filteredTotalQty,
            'filteredTotalCost' => $filteredTotalCost,
            'filteredTotalSell' => $filteredTotalSell,
            'exportRows' => $exportRows,
            'canViewProfit' => $canViewProfit,
        ]);
    }
}
