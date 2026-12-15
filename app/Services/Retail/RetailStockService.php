<?php

namespace App\Services\Retail;

use App\Models\Retail\RetailProduct;
use App\Models\Retail\RetailPurchaseOrderDetail;
use App\Services\Shared\ActivityLogger;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class RetailStockService
{
    /**
     * Increase stock on purchase creation using weighted average cost (bcmath).
     */
    public function increaseForPurchase(RetailProduct $product, int|float|string $qty, int|float|string $unitCost): void
    {
        $existingQty = (int) round((float) ($product->quantity ?? 0));
        $addQty = (int) round((float) $qty);
        $existingCost = Money::normalize($product->cost_price);
        $purchaseCost = Money::normalize($unitCost);

        if ($addQty <= 0) {
            throw new InvalidArgumentException("Purchase quantity must be greater than zero for product #{$product->id}.");
        }

        $newQty = $existingQty + $addQty;

        if ($existingQty > 0 && $newQty > 0) {
            $oldTotal = Money::mul($existingCost, $existingQty, 6);
            $newTotal = Money::mul($purchaseCost, $addQty, 6);
            $newCost = Money::div(Money::add($oldTotal, $newTotal, 6), $newQty, 2);
        } else {
            $newCost = Money::round($purchaseCost, 2);
        }

        $product->quantity = (string) $newQty;
        $product->cost_price = $newCost;
        $product->status = $newQty > 0 ? 'Available' : 'Out of Stock';
        $product->save();
    }

    /**
     * Adjust stock and WAC incrementally during purchase update (legacy single-cost signature).
     */
    public function applyPurchaseDelta(
        RetailProduct $product,
        int $oldQty,
        string $oldCost,
        int $newQty,
        string $newCost,
        ?int $purchaseId = null,
    ): void {
        $this->applyPurchaseValueDelta(
            $product,
            $oldQty,
            Money::mul(Money::normalize($oldCost), $oldQty, 6),
            $newQty,
            Money::mul(Money::normalize($newCost), $newQty, 6),
            $purchaseId,
        );
    }

    /**
     * Adjust stock and WAC using exact aggregated line values (supports duplicate-SKU multi-line purchases,
     * partial-sales cost edits without WAC blowup, removed-line fallback, and pre-existing negative stock).
     */
    public function applyPurchaseValueDelta(
        RetailProduct $product,
        int $oldQty,
        string $oldTotalValue,
        int $newQty,
        string $newTotalValue,
        ?int $purchaseId = null,
    ): void {
        $oldVal = Money::normalize($oldTotalValue, 6);
        $newVal = Money::normalize($newTotalValue, 6);
        $deltaQty = $newQty - $oldQty;

        // Exact no-op when total quantity and total value for this product are unchanged (e.g. untouched duplicate-SKU save).
        if ($deltaQty === 0 && Money::cmp($oldVal, $newVal, 6) === 0) {
            return;
        }

        // Complete removal of a product from a purchase routes through purchase-delete reversal for proper cost fallback.
        if ($newQty === 0 && $oldQty > 0 && $purchaseId !== null) {
            $oldAvgCost = Money::div($oldVal, $oldQty, 6);
            $this->reverseForPurchaseDelete($product, $oldQty, $oldAvgCost, $purchaseId);

            return;
        }

        $currentStock = (int) round((float) ($product->quantity ?? 0));
        $currentCost = Money::maxZero($product->cost_price ?? 0);
        $finalStock = $currentStock + $deltaQty;

        if ($deltaQty < 0 && $finalStock < 0) {
            throw new InvalidArgumentException("Insufficient stock for '{$product->product_name}'. Current: {$currentStock}, reduction: ".abs($deltaQty));
        }

        $oldAvgCost = $oldQty > 0 ? Money::div($oldVal, $oldQty, 6) : '0.000000';
        $newAvgCost = $newQty > 0 ? Money::div($newVal, $newQty, 6) : '0.000000';

        if ($currentStock <= 0) {
            // Guard pre-existing zero/negative stock (e.g. legacy qty = -1): never produce negative or blown-up WAC.
            if ($newQty > 0 && Money::cmp($newAvgCost, 0, 6) > 0) {
                $product->cost_price = Money::round($newAvgCost, 2);
            } elseif ($purchaseId !== null) {
                $product->cost_price = $this->fallbackLatestPurchaseCost($product->id, $purchaseId, $currentCost);
            }
        } elseif ($finalStock <= 0) {
            if ($newQty > 0 && Money::cmp($newAvgCost, 0, 6) > 0) {
                $product->cost_price = Money::round($newAvgCost, 2);
            } elseif ($purchaseId !== null) {
                $product->cost_price = $this->fallbackLatestPurchaseCost($product->id, $purchaseId, $currentCost);
            }
        } elseif ($oldQty > 0 && $currentStock < $oldQty) {
            // Part of this purchase was already sold: apply cost/qty delta ONLY to the remaining in-stock portion
            // so editing unit cost (e.g. 100 -> 120 on 10 units after selling 9) does not blow up WAC to 300.00.
            $remainingFromOld = min($currentStock, $oldQty);
            $currentValue = Money::mul($currentCost, $currentStock, 6);

            if ($deltaQty === 0) {
                $unitDelta = Money::sub($newAvgCost, $oldAvgCost, 6);
                $adjustedDeltaValue = Money::mul($unitDelta, $remainingFromOld, 6);
            } else {
                $newPortionInStock = max(0, $remainingFromOld + $deltaQty);
                $adjustedDeltaValue = Money::sub(
                    Money::mul($newAvgCost, $newPortionInStock, 6),
                    Money::mul($oldAvgCost, $remainingFromOld, 6),
                    6,
                );
            }

            $finalValue = Money::add($currentValue, $adjustedDeltaValue, 6);
            if (Money::cmp($finalValue, 0, 6) > 0) {
                $product->cost_price = Money::div($finalValue, $finalStock, 2);
            } elseif (Money::cmp($newAvgCost, 0, 6) > 0) {
                $product->cost_price = Money::round($newAvgCost, 2);
            } elseif ($purchaseId !== null) {
                $product->cost_price = $this->fallbackLatestPurchaseCost($product->id, $purchaseId, $currentCost);
            }
        } else {
            $currentValue = Money::mul($currentCost, $currentStock, 6);
            $deltaValue = Money::sub($newVal, $oldVal, 6);
            $finalValue = Money::add($currentValue, $deltaValue, 6);

            if (Money::cmp($finalValue, 0, 6) > 0) {
                $product->cost_price = Money::div($finalValue, $finalStock, 2);
            } elseif (Money::cmp($newAvgCost, 0, 6) > 0) {
                $product->cost_price = Money::round($newAvgCost, 2);
            } elseif ($purchaseId !== null) {
                $product->cost_price = $this->fallbackLatestPurchaseCost($product->id, $purchaseId, $currentCost);
            }
        }

        $product->quantity = (string) $finalStock;
        $product->status = $finalStock > 0 ? 'Available' : 'Out of Stock';
        $product->save();
    }

    /**
     * Reverse stock and WAC on purchase deletion (or full product removal during edit).
     */
    public function reverseForPurchaseDelete(
        RetailProduct $product,
        int $qtyToReverse,
        string $purchaseCost,
        int $excludePurchaseId,
    ): void {
        $currentQty = (int) round((float) ($product->quantity ?? 0));
        if ($qtyToReverse <= 0) {
            return;
        }

        if ($currentQty < $qtyToReverse) {
            throw new InvalidArgumentException("Cannot reverse {$qtyToReverse} unit(s) of '{$product->product_name}'; only {$currentQty} in stock.");
        }

        $newQty = $currentQty - $qtyToReverse;
        $currentCost = Money::maxZero($product->cost_price ?? 0);

        if ($newQty > 0) {
            $remainingValue = Money::sub(
                Money::mul($currentCost, $currentQty, 6),
                Money::mul(Money::normalize($purchaseCost, 6), $qtyToReverse, 6),
                6,
            );

            if (Money::cmp($remainingValue, 0, 6) > 0) {
                $candidateCost = Money::div($remainingValue, $newQty, 2);

                // Guard partial-sales WAC blowup (e.g. deleting a 10@100 purchase after selling 8 of 20 units @ 150
                // would yield (12*150 - 10*100)/2 = 400.00 even when the highest remaining purchase cost is 200.00).
                $otherBounds = RetailPurchaseOrderDetail::where('product_id', $product->id)
                    ->where('purchase_id', '!=', $excludePurchaseId)
                    ->selectRaw('COUNT(*) as cnt, MAX(CAST(COALESCE(cost_price, 0) AS DECIMAL(15,2))) as max_cost, MIN(CAST(COALESCE(cost_price, 0) AS DECIMAL(15,2))) as min_cost')
                    ->first();

                if (($otherBounds->cnt ?? 0) > 0) {
                    $maxAllowed = Money::cmp($otherBounds->max_cost ?? 0, $currentCost) >= 0
                        ? Money::round($otherBounds->max_cost ?? 0)
                        : Money::round($currentCost);
                    $minAllowed = Money::cmp($otherBounds->min_cost ?? 0, $currentCost) <= 0
                        ? Money::round($otherBounds->min_cost ?? 0)
                        : Money::round($currentCost);

                    if (Money::cmp($candidateCost, $maxAllowed) > 0 || Money::cmp($candidateCost, $minAllowed) < 0) {
                        $product->cost_price = $this->fallbackLatestPurchaseCost($product->id, $excludePurchaseId, $currentCost);
                    } else {
                        $product->cost_price = $candidateCost;
                    }
                } else {
                    $product->cost_price = $candidateCost;
                }
            } else {
                $product->cost_price = $this->fallbackLatestPurchaseCost($product->id, $excludePurchaseId, $currentCost);
            }
        } else {
            $product->cost_price = $this->fallbackLatestPurchaseCost($product->id, $excludePurchaseId, $currentCost);
        }

        $product->quantity = (string) $newQty;
        $product->status = $newQty > 0 ? 'Available' : 'Out of Stock';
        $product->save();
    }

    /**
     * Deduct stock for a Retail POS sale or purchase return (blocks negative stock).
     */
    public function deduct(RetailProduct $product, int $qty, string $context = 'sale'): void
    {
        if ($qty <= 0) {
            throw new InvalidArgumentException("Quantity must be greater than zero for {$context}.");
        }

        $available = (int) round((float) ($product->quantity ?? 0));
        if ($available < $qty) {
            throw new InvalidArgumentException("Insufficient stock for '{$product->product_name}'. Available: {$available}, Requested: {$qty}.");
        }

        $newQty = $available - $qty;
        $product->quantity = (string) $newQty;
        $product->status = $newQty > 0 ? 'Available' : 'Out of Stock';
        $product->save();
    }

    /**
     * Restore stock on sales return or invoice quantity reduction.
     */
    public function restore(RetailProduct $product, int $qty): void
    {
        if ($qty <= 0) {
            return;
        }

        $current = (int) round((float) ($product->quantity ?? 0));
        $newQty = $current + $qty;
        $product->quantity = (string) $newQty;
        $product->status = $newQty > 0 ? 'Available' : 'Out of Stock';
        $product->save();
    }

    /**
     * Atomic, locked manual stock adjustment from Stock Overview.
     */
    public function manualAdjust(int $productId, int $newQuantity, ?string $reason = null, ?int $userId = null): RetailProduct
    {
        if ($newQuantity < 0) {
            throw new InvalidArgumentException('Stock quantity cannot be negative.');
        }

        return DB::transaction(function () use ($productId, $newQuantity, $reason): RetailProduct {
            $product = RetailProduct::lockForUpdate()->findOrFail($productId);
            $oldQuantity = (int) round((float) ($product->quantity ?? 0));
            $delta = $newQuantity - $oldQuantity;

            $product->quantity = (string) $newQuantity;
            $product->status = $newQuantity > 0 ? 'Available' : 'Out of Stock';
            $product->save();

            ActivityLogger::log(
                'Update',
                'Retail / Stock Overview',
                "Adjusted stock for '{$product->product_name}' from {$oldQuantity} to {$newQuantity} (delta: {$delta})",
                [
                    'product_id' => $product->id,
                    'old_qty' => $oldQuantity,
                    'new_qty' => $newQuantity,
                    'delta' => $delta,
                    'reason' => $reason,
                ],
            );

            return $product;
        });
    }

    /**
     * Compute authoritative Retail stock valuation summary.
     *
     * @return array{total_products: int, total_units: int, cost_value: string, sell_value: string, potential_margin: string, markup_percent: float, out_of_stock: int, low_stock: int, available: int}
     */
    public function summaryMetrics(): array
    {
        $qtyExpr = "CAST(COALESCE(NULLIF(TRIM(quantity), ''), '0') AS SIGNED)";
        $costExpr = "CAST(COALESCE(NULLIF(TRIM(cost_price), ''), '0') AS DECIMAL(15,2))";
        $sellExpr = "CAST(COALESCE(NULLIF(TRIM(sell_price), ''), '0') AS DECIMAL(15,2))";

        $row = DB::table('products')->selectRaw("
            COUNT(*) as total_products,
            COALESCE(SUM(CASE WHEN {$qtyExpr} > 0 THEN {$qtyExpr} ELSE 0 END), 0) as total_units,
            COALESCE(SUM(CASE WHEN {$qtyExpr} > 0 THEN {$costExpr} * {$qtyExpr} ELSE 0 END), 0) as cost_value,
            COALESCE(SUM(CASE WHEN {$qtyExpr} > 0 THEN {$sellExpr} * {$qtyExpr} ELSE 0 END), 0) as sell_value,
            SUM(CASE WHEN {$qtyExpr} <= 0 THEN 1 ELSE 0 END) as out_of_stock,
            SUM(CASE WHEN {$qtyExpr} > 0 AND {$qtyExpr} <= 5 THEN 1 ELSE 0 END) as low_stock,
            SUM(CASE WHEN {$qtyExpr} > 5 THEN 1 ELSE 0 END) as available
        ")->first();

        $costVal = Money::round($row->cost_value ?? 0);
        $sellVal = Money::round($row->sell_value ?? 0);
        $margin = Money::sub($sellVal, $costVal);
        $markup = Money::cmp($costVal, 0) > 0 ? (float) Money::div(Money::mul($margin, 100, 4), $costVal, 1) : 0.0;

        return [
            'total_products' => (int) ($row->total_products ?? 0),
            'total_units' => (int) ($row->total_units ?? 0),
            'cost_value' => $costVal,
            'sell_value' => $sellVal,
            'potential_margin' => $margin,
            'markup_percent' => $markup,
            'out_of_stock' => (int) ($row->out_of_stock ?? 0),
            'low_stock' => (int) ($row->low_stock ?? 0),
            'available' => (int) ($row->available ?? 0),
        ];
    }

    private function fallbackLatestPurchaseCost(int $productId, int $excludePurchaseId, string $defaultCost): string
    {
        $latest = RetailPurchaseOrderDetail::where('product_id', $productId)
            ->where('purchase_id', '!=', $excludePurchaseId)
            ->latest('id')
            ->first();

        return $latest ? Money::round($latest->cost_price, 2) : Money::round($defaultCost, 2);
    }
}
