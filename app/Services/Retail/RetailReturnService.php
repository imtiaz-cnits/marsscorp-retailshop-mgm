<?php

namespace App\Services\Retail;

use App\Models\Retail\RetailCustomer;
use App\Models\Retail\RetailOrder;
use App\Models\Retail\RetailOrderDetail;
use App\Models\Retail\RetailProduct;
use App\Models\Retail\RetailProductReturn;
use App\Models\Retail\RetailPurchase;
use App\Models\Retail\RetailPurchaseOrderDetail;
use App\Models\Retail\RetailPurchaseReturn;
use App\Models\Retail\RetailSupplier;
use App\Services\Shared\ActivityLogger;
use App\Services\Shared\DocumentSequenceService;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class RetailReturnService
{
    private readonly DocumentSequenceService $sequenceService;

    public function __construct(
        private readonly RetailStockService $stockService,
        ?DocumentSequenceService $sequenceService = null,
    ) {
        $this->sequenceService = $sequenceService ?? app(DocumentSequenceService::class);
    }

    /**
     * Process a batch Retail Sales Return atomically.
     * Canonical lock order: Sequence (Step 0) -> Customer (Step 1) -> Order (Step 2) -> Details (Step 3) -> Returns (Step 4) -> Products (Step 5).
     *
     * @param  array<int, array{order_detail_id: int, quantity: int}>  $items
     * @return Collection<int, RetailProductReturn>
     */
    public function createSalesReturn(int $orderId, array $items, string $date, int $userId): Collection
    {
        $items = array_values(array_filter($items, fn ($i) => (int) ($i['quantity'] ?? 0) > 0));
        if (count($items) === 0) {
            throw new InvalidArgumentException('Specify at least one product with a return quantity greater than zero.');
        }

        $peekCustomerId = RetailOrder::whereKey($orderId)->value('customer_id');

        return DB::transaction(function () use ($orderId, $items, $date, $userId, $peekCustomerId): Collection {
            // Step 0: Allocate return number atomically from document_sequences
            $returnNumber = $this->generateSalesReturnNumber();

            // Step 1: Lock Party (customer) BEFORE locking order header
            if ($peekCustomerId) {
                RetailCustomer::whereKey((int) $peekCustomerId)->lockForUpdate()->first();
            }

            // Step 2: Lock Order header
            $order = RetailOrder::lockForUpdate()->findOrFail($orderId);
            if ($order->customer_id && (int) $order->customer_id !== (int) $peekCustomerId) {
                RetailCustomer::whereKey((int) $order->customer_id)->lockForUpdate()->first();
            }

            // Aggregate duplicate order_detail_id entries safely
            $requestedByDetail = [];
            foreach ($items as $item) {
                $did = (int) $item['order_detail_id'];
                $requestedByDetail[$did] = ($requestedByDetail[$did] ?? 0) + (int) $item['quantity'];
            }
            ksort($requestedByDetail);

            // Step 3: Lock Order Details (id ASC)
            $details = RetailOrderDetail::where('order_id', $order->id)
                ->whereIn('id', array_keys($requestedByDetail))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($details->count() !== count($requestedByDetail)) {
                throw new InvalidArgumentException('One or more line items do not belong to this invoice.');
            }

            // Step 4: Lock existing Product Returns (id ASC)
            $existingReturns = RetailProductReturn::where('order_id', $order->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Step 5: Lock Products (id ASC)
            $productIds = $details->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $products = RetailProduct::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $formattedDate = Carbon::parse($date)->toDateString();

            $subTotal = Money::round($order->sub_total ?? 0);
            $orderDiscount = Money::maxZero($order->discount_amount ?? 0);

            $alreadyDiscReturned = Money::sum($existingReturns->pluck('discount_amount'));
            $remainingDiscount = Money::maxZero(Money::sub($orderDiscount, $alreadyDiscReturned));
            $remainingDue = Money::maxZero($order->due_amount ?? 0);

            $created = collect();
            $totalDueReduced = '0.00';

            foreach ($requestedByDetail as $detailId => $returnQty) {
                $detail = $details->get($detailId);
                $priorTableReturned = (int) $existingReturns
                    ->filter(fn ($r) => (int) ($r->order_detail_id ?? 0) === (int) $detail->id
                        || ($r->order_detail_id === null && $r->product_id !== null && (int) $r->product_id === (int) $detail->product_id))
                    ->sum('quantity');

                $priorReturned = max((int) ($detail->return_quantity ?? 0), $priorTableReturned);
                $soldQty = (int) round((float) $detail->quantity);
                $available = max(0, $soldQty - $priorReturned);

                if (! $products->has((int) $detail->product_id)) {
                    throw new InvalidArgumentException("Cannot process sales return for deleted product (#{$detail->product_id}) because the product record no longer exists.");
                }

                if ($returnQty > $available) {
                    $pName = $products->get((int) $detail->product_id)?->product_name ?? "#{$detail->product_id}";
                    throw new InvalidArgumentException("Cannot return {$returnQty} unit(s) of '{$pName}'; only {$available} returnable.");
                }

                $unitPrice = Money::round($detail->selling_price);
                $lineAmount = Money::mul($unitPrice, $returnQty);
                $proportionalDisc = (Money::cmp($subTotal, 0) > 0 && Money::cmp($orderDiscount, 0) > 0)
                    ? Money::div(Money::mul($lineAmount, $orderDiscount, 6), $subTotal, 2)
                    : '0.00';
                $discToReduce = Money::min($proportionalDisc, $remainingDiscount);
                $remainingDiscount = Money::maxZero(Money::sub($remainingDiscount, $discToReduce));

                $netLineCredit = Money::maxZero(Money::sub($lineAmount, $discToReduce));
                $dueToReduce = Money::min($netLineCredit, $remainingDue);
                $remainingDue = Money::maxZero(Money::sub($remainingDue, $dueToReduce));
                $totalDueReduced = Money::add($totalDueReduced, $dueToReduce);

                $ret = RetailProductReturn::create([
                    'return_number' => $returnNumber,
                    'order_id' => $order->id,
                    'order_detail_id' => $detail->id,
                    'product_id' => $detail->product_id,
                    'customer_id' => $order->customer_id,
                    'quantity' => $returnQty,
                    'unit_price' => $unitPrice,
                    'amount' => $lineAmount,
                    'discount_amount' => $discToReduce,
                    'due_amount' => $dueToReduce,
                    'date' => $formattedDate,
                    'user_id' => $userId,
                ]);

                $detail->return_quantity = $priorReturned + $returnQty;
                $detail->save();

                $this->stockService->restore($products->get((int) $detail->product_id), $returnQty);
                $created->push($ret);
            }

            // Keep both return_adjustment_amount and due_amount strictly synchronized (fixes FIN-03)
            $order->return_adjustment_amount = Money::add($order->return_adjustment_amount ?? 0, $totalDueReduced);
            $order->due_amount = Money::maxZero(Money::sub($order->due_amount ?? 0, $totalDueReduced));
            $order->save();

            ActivityLogger::log(
                'Return',
                'Retail / Sales Return',
                "Processed Retail sales return {$returnNumber} for invoice {$order->order_no} (Due adjusted: ৳{$totalDueReduced})",
                ['order_id' => $order->id, 'return_number' => $returnNumber],
            );

            return $created;
        });
    }

    /**
     * Process a batch Retail Purchase Return atomically.
     * Canonical lock order: Sequence (Step 0) -> Supplier (Step 1) -> Purchase (Step 2) -> Details (Step 3) -> Returns (Step 4) -> Products (Step 5).
     * Reverses proportional purchase discount so discounted purchases never over-credit supplier payable (NEW-19).
     *
     * @param  array<int, array{purchase_order_detail_id: int, quantity: int}>  $items
     * @return Collection<int, RetailPurchaseReturn>
     */
    public function createPurchaseReturn(int $purchaseId, array $items, string $date, int $userId): Collection
    {
        $items = array_values(array_filter($items, fn ($i) => (int) ($i['quantity'] ?? 0) > 0));
        if (count($items) === 0) {
            throw new InvalidArgumentException('Specify at least one product with a return quantity greater than zero.');
        }

        $peekSupplierId = RetailPurchase::whereKey($purchaseId)->value('supplier_id');

        return DB::transaction(function () use ($purchaseId, $items, $date, $userId, $peekSupplierId): Collection {
            // Step 0: Allocate return number atomically from document_sequences
            $returnNumber = $this->generatePurchaseReturnNumber();

            // Step 1: Lock Party (supplier) BEFORE locking purchase header (matches paySupplierDue)
            if ($peekSupplierId) {
                RetailSupplier::lockForUpdate()->findOrFail((int) $peekSupplierId);
            }

            // Step 2: Lock Purchase header
            $purchase = RetailPurchase::lockForUpdate()->findOrFail($purchaseId);
            if ($purchase->supplier_id && (int) $purchase->supplier_id !== (int) $peekSupplierId) {
                RetailSupplier::lockForUpdate()->findOrFail((int) $purchase->supplier_id);
            }

            $requestedByDetail = [];
            foreach ($items as $item) {
                $did = (int) $item['purchase_order_detail_id'];
                $requestedByDetail[$did] = ($requestedByDetail[$did] ?? 0) + (int) $item['quantity'];
            }
            ksort($requestedByDetail);

            // Step 3: Lock all Purchase Details for this purchase (id ASC)
            $allDetails = RetailPurchaseOrderDetail::where('purchase_id', $purchase->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach (array_keys($requestedByDetail) as $did) {
                if (! $allDetails->has($did)) {
                    throw new InvalidArgumentException('One or more line items do not belong to this purchase.');
                }
            }

            // Step 4: Lock existing Purchase Returns (id ASC)
            $existingReturns = RetailPurchaseReturn::where('purchase_id', $purchase->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Step 5: Lock Products (id ASC)
            $productIds = collect(array_keys($requestedByDetail))
                ->map(fn ($did) => (int) $allDetails->get($did)->product_id)
                ->unique()
                ->sort()
                ->values()
                ->all();
            $products = RetailProduct::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $formattedDate = Carbon::parse($date)->toDateString();

            $grandSubtotal = Money::round($purchase->grand_subtotal ?? 0);
            $purchaseDiscount = Money::maxZero($purchase->discount_amount ?? 0);
            $alreadyDiscReturned = Money::sum($existingReturns->pluck('discount_amount'));
            $remainingDiscount = Money::maxZero(Money::sub($purchaseDiscount, $alreadyDiscReturned));

            // Pre-validate quantities against both detail.return_quantity and purchase_returns table sum,
            // and detect whether this batch completes a 100% return of all remaining purchase units.
            $priorReturnedByDetail = [];
            $totalRemainingAfterThisReturn = 0;
            foreach ($allDetails as $dId => $detail) {
                $boughtQty = (int) round((float) $detail->quantity);
                $priorTableReturned = (int) $existingReturns
                    ->filter(fn ($r) => (int) ($r->purchase_order_detail_id ?? 0) === (int) $detail->id
                        || ($r->purchase_order_detail_id === null && $r->product_id !== null && (int) $r->product_id === (int) $detail->product_id))
                    ->sum('quantity');
                $priorReturned = max((int) ($detail->return_quantity ?? 0), $priorTableReturned);
                $priorReturnedByDetail[$dId] = $priorReturned;

                $reqQty = (int) ($requestedByDetail[$dId] ?? 0);
                $available = max(0, $boughtQty - $priorReturned);
                if ($reqQty > $available) {
                    $pName = $products->get((int) $detail->product_id)?->product_name ?? "#{$detail->product_id}";
                    throw new InvalidArgumentException("Cannot return {$reqQty} unit(s) of '{$pName}'; only {$available} returnable.");
                }

                $totalRemainingAfterThisReturn += max(0, $available - $reqQty);
            }
            $isFinalFullReturn = ($totalRemainingAfterThisReturn === 0);

            $remainingDue = Money::maxZero($purchase->due_amount ?? 0);
            $totalDueReduced = '0.00';
            $created = collect();
            $detailIdsOrdered = array_keys($requestedByDetail);
            $lastIdx = count($detailIdsOrdered) - 1;

            foreach ($detailIdsOrdered as $idx => $detailId) {
                $returnQty = $requestedByDetail[$detailId];
                $detail = $allDetails->get($detailId);
                $priorReturned = $priorReturnedByDetail[$detailId];

                $product = $products->get((int) $detail->product_id);
                $this->stockService->deduct($product, $returnQty, 'Retail purchase return');

                $unitCost = Money::round($detail->cost_price);
                $lineAmount = Money::mul($unitCost, $returnQty);

                if ($isFinalFullReturn && $idx === $lastIdx) {
                    $discToReduce = $remainingDiscount;
                } else {
                    $proportionalDisc = (Money::cmp($grandSubtotal, 0) > 0 && Money::cmp($purchaseDiscount, 0) > 0)
                        ? Money::div(Money::mul($lineAmount, $purchaseDiscount, 6), $grandSubtotal, 2)
                        : '0.00';
                    $discToReduce = Money::min($proportionalDisc, $remainingDiscount);
                }
                $remainingDiscount = Money::maxZero(Money::sub($remainingDiscount, $discToReduce));

                $netLineCredit = Money::maxZero(Money::sub($lineAmount, $discToReduce));
                $dueReduced = Money::min($netLineCredit, $remainingDue);
                $remainingDue = Money::maxZero(Money::sub($remainingDue, $dueReduced));
                $totalDueReduced = Money::add($totalDueReduced, $dueReduced);

                $ret = RetailPurchaseReturn::create([
                    'return_number' => $returnNumber,
                    'purchase_id' => $purchase->id,
                    'purchase_order_detail_id' => $detail->id,
                    'supplier_id' => $purchase->supplier_id,
                    'product_id' => $detail->product_id,
                    'quantity' => $returnQty,
                    'unit_price' => $unitCost,
                    'amount' => $lineAmount,
                    'discount_amount' => $discToReduce,
                    'due_amount' => $dueReduced,
                    'date' => $formattedDate,
                    'user_id' => $userId,
                ]);

                $detail->return_quantity = $priorReturned + $returnQty;
                $detail->save();
                $created->push($ret);
            }

            // Adjust ONLY the purchase (NEVER double-deduct supplier.purchase_payable_amount!)
            $purchase->return_adjustment_amount = Money::add($purchase->return_adjustment_amount ?? 0, $totalDueReduced);
            $purchase->due_amount = Money::maxZero(Money::sub($purchase->due_amount ?? 0, $totalDueReduced));
            $purchase->purchase_payable_amount = $purchase->due_amount;
            $purchase->save();

            ActivityLogger::log(
                'Return',
                'Retail / Purchase Return',
                "Processed Retail purchase return {$returnNumber} for {$purchase->purchase_id} (Due adjusted: ৳{$totalDueReduced})",
                ['purchase_id' => $purchase->id, 'return_number' => $returnNumber],
            );

            return $created;
        });
    }

    private function generateSalesReturnNumber(): string
    {
        return $this->sequenceService->nextFormatted('retail_sales_return', '#RET', 5, 'product_returns', 'return_number');
    }

    private function generatePurchaseReturnNumber(): string
    {
        return $this->sequenceService->nextFormatted('retail_purchase_return', '#PRET', 5, 'purchase_returns', 'return_number');
    }
}
