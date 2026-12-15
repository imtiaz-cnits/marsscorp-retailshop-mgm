<?php

namespace App\Services\Battery;

use App\Models\Battery\BatteryProduct;
use App\Models\Battery\BatteryPurchase;
use App\Models\Battery\BatteryPurchaseOrderDetail;
use App\Models\Battery\BatteryPurchasePaymentDetail;
use App\Models\Battery\BatteryPurchaseReturn;
use App\Models\Battery\BatterySupplier;
use App\Models\Battery\BatterySupplierDueCollection;
use App\Services\Shared\ActivityLogger;
use App\Services\Shared\DocumentSequenceService;
use App\Services\Shared\SafeImageUploadService;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * 100% Isolated Battery Purchase Service — fixes FIN-09 post-commit crashes & missing locks.
 */
class BatteryPurchaseService
{
    private readonly DocumentSequenceService $sequenceService;

    public function __construct(
        private readonly BatteryStockService $stockService,
        private readonly SafeImageUploadService $uploadService,
        ?DocumentSequenceService $sequenceService = null,
    ) {
        $this->sequenceService = $sequenceService ?? app(DocumentSequenceService::class);
    }

    /**
     * Canonical lock order: Sequence (Step 0) -> Supplier (Step 1) -> Products (Step 5).
     */
    public function create(array $data, int $userId): BatteryPurchase
    {
        $items = array_values($data['items'] ?? []);
        if (count($items) === 0) {
            throw new InvalidArgumentException('At least one battery product item is required.');
        }

        return DB::transaction(function () use ($data, $items, $userId): BatteryPurchase {
            // Step 0: Allocate purchase code atomically from document_sequences
            $purchaseCode = $this->generatePurchaseCode();

            // Step 1: Lock Supplier
            BatterySupplier::lockForUpdate()->findOrFail($data['supplier_id']);

            // Step 5: Lock Products (id ASC)
            $productIds = collect($items)->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $products = BatteryProduct::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $grandSubtotal = '0.00';
            $normalizedItems = [];

            foreach ($items as $item) {
                $pid = (int) $item['product_id'];
                $qty = (int) $item['quantity'];
                $cost = Money::round($item['cost_price']);

                if (! $products->has($pid)) {
                    throw new InvalidArgumentException("Battery product #{$pid} not found.");
                }
                if ($qty <= 0 || Money::cmp($cost, 0) < 0) {
                    throw new InvalidArgumentException('Invalid battery purchase item quantity or cost.');
                }

                $lineSubtotal = Money::mul($cost, $qty);
                $grandSubtotal = Money::add($grandSubtotal, $lineSubtotal);
                $normalizedItems[] = [
                    'product' => $products->get($pid),
                    'quantity' => $qty,
                    'cost_price' => $cost,
                    'subtotal' => $lineSubtotal,
                ];
            }

            $deliveryCharge = Money::maxZero($data['delivery_charge'] ?? 0);
            $discountType = ($data['discount_type'] ?? 'fixed') === 'percent' ? 'percent' : 'fixed';
            $discountRate = $discountType === 'percent' ? Money::maxZero($data['discount_rate'] ?? 0) : null;
            $discountAmount = $discountType === 'percent'
                ? Money::min(Money::percent($grandSubtotal, $discountRate), $grandSubtotal)
                : Money::min(Money::maxZero($data['discount_amount'] ?? 0), $grandSubtotal);

            $netPayable = Money::maxZero(Money::add(Money::sub($grandSubtotal, $discountAmount), $deliveryCharge));
            $paidAmount = Money::min(Money::maxZero($data['paid_amount'] ?? 0), $netPayable);
            $dueAmount = Money::maxZero(Money::sub($netPayable, $paidAmount));

            $date = Carbon::parse($data['date'])->toDateString();

            $purchase = BatteryPurchase::create([
                'purchase_id' => $purchaseCode,
                'referance_no' => $data['referance_no'] ?? null,
                'grand_subtotal' => $grandSubtotal,
                'delivery_charge' => $deliveryCharge,
                'discount_amount' => $discountAmount,
                'discount_type' => $discountType,
                'discount_rate' => $discountRate,
                'return_adjustment_amount' => '0.00',
                'purchase_payable_amount' => $dueAmount,
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'date' => $date,
                'attach_document' => $data['attach_document'] ?? null,
                'supplier_id' => (int) $data['supplier_id'],
                'user_id' => $userId,
            ]);

            foreach ($normalizedItems as $line) {
                BatteryPurchaseOrderDetail::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $line['product']->id,
                    'quantity' => $line['quantity'],
                    'return_quantity' => 0,
                    'cost_price' => $line['cost_price'],
                    'subtotal' => $line['subtotal'],
                    'user_id' => $userId,
                ]);

                $this->stockService->increaseForPurchase($line['product'], $line['quantity'], $line['cost_price']);
            }

            if (Money::cmp($paidAmount, 0) > 0) {
                BatteryPurchasePaymentDetail::create([
                    'purchases_id' => $purchase->id,
                    'paid_amount' => $paidAmount,
                    'discount_amount' => $discountAmount,
                    'payment_method' => $data['payment_method'] ?? 'Cash',
                    'transaction_id' => $data['transaction_id'] ?? null,
                    'payment_status' => Money::cmp($dueAmount, 0) <= 0 ? 'Fully Paid' : 'Partial Paid',
                    'purchase_due_collection_date' => $date,
                    'user_id' => $userId,
                ]);
            }

            ActivityLogger::log(
                'Purchase',
                'Battery / Purchase',
                "Created Battery purchase {$purchase->purchase_id} (Total: ৳{$netPayable}, Paid: ৳{$paidAmount}, Due: ৳{$dueAmount})",
                ['purchase_id' => $purchase->id, 'purchase_code' => $purchase->purchase_id],
            );

            return $purchase->fresh(['supplier', 'orderDetails.product', 'paymentDetails']);
        });
    }

    /**
     * Canonical lock order: Suppliers (Step 1, id ASC) -> Purchase (Step 2) -> Details (Step 3) -> Returns & Payments (Step 4) -> Products (Step 5).
     */
    public function update(int $purchaseId, array $data, int $userId): BatteryPurchase
    {
        $items = array_values($data['items'] ?? []);
        if (count($items) === 0) {
            throw new InvalidArgumentException('Battery purchase must contain at least one product.');
        }

        $peekSupplierId = BatteryPurchase::whereKey($purchaseId)->value('supplier_id');
        $requestedSupplierId = isset($data['supplier_id']) && $data['supplier_id'] !== '' ? (int) $data['supplier_id'] : null;

        return DB::transaction(function () use ($purchaseId, $data, $items, $userId, $peekSupplierId, $requestedSupplierId): BatteryPurchase {
            // Step 1: Lock Suppliers (id ASC)
            $supplierIdsToLock = collect([$peekSupplierId, $requestedSupplierId])
                ->filter(fn ($id) => $id !== null && (int) $id > 0)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();
            $lockedSuppliers = ! empty($supplierIdsToLock)
                ? BatterySupplier::whereIn('id', $supplierIdsToLock)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            // Step 2: Lock Purchase header
            $purchase = BatteryPurchase::lockForUpdate()->findOrFail($purchaseId);
            $targetSupplierId = $requestedSupplierId ?? (int) $purchase->supplier_id;

            if ($targetSupplierId > 0 && ! $lockedSuppliers->has($targetSupplierId)) {
                $foundTarget = BatterySupplier::whereKey($targetSupplierId)->lockForUpdate()->first();
                if (! $foundTarget) {
                    throw new InvalidArgumentException("Target battery supplier #{$targetSupplierId} not found.");
                }
                $lockedSuppliers->put($targetSupplierId, $foundTarget);
            }
            if ($targetSupplierId <= 0 || ! $lockedSuppliers->has($targetSupplierId)) {
                throw new InvalidArgumentException('Valid battery supplier is required for purchase.');
            }
            if ($purchase->supplier_id && ! $lockedSuppliers->has((int) $purchase->supplier_id)) {
                BatterySupplier::whereKey((int) $purchase->supplier_id)->lockForUpdate()->first();
            }

            // Step 3: Lock Purchase Order Details (id ASC)
            $oldDetails = BatteryPurchaseOrderDetail::where('purchase_id', $purchase->id)->orderBy('id')->lockForUpdate()->get();

            // Step 4: Lock Purchase Returns & Payments (id ASC)
            $returns = BatteryPurchaseReturn::where('purchase_id', $purchase->id)->orderBy('id')->lockForUpdate()->get();
            $payments = BatteryPurchasePaymentDetail::where('purchases_id', $purchase->id)->orderBy('id')->lockForUpdate()->get();

            // NEW-22: Block supplier reassignment when purchase returns exist
            $hasAnyReturns = $returns->isNotEmpty()
                || $oldDetails->contains(fn ($d) => (int) ($d->return_quantity ?? 0) > 0);
            if ((int) $purchase->supplier_id !== $targetSupplierId && $hasAnyReturns) {
                throw new InvalidArgumentException('Cannot change battery purchase supplier when purchase returns exist for this purchase.');
            }

            // Step 5: Lock Products (id ASC)
            $allProductIds = $oldDetails->pluck('product_id')
                ->merge(collect($items)->pluck('product_id'))
                ->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $products = BatteryProduct::whereIn('id', $allProductIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $linkedReturnsByDetailId = [];
            $linkedReturnsByProduct = [];
            $legacyUnlinkedReturnsByProduct = [];
            foreach ($returns as $ret) {
                if ($ret->purchase_order_detail_id !== null) {
                    $did = (int) $ret->purchase_order_detail_id;
                    $linkedReturnsByDetailId[$did] = ($linkedReturnsByDetailId[$did] ?? 0) + (int) $ret->quantity;
                    if ($ret->product_id !== null) {
                        $rPid = (int) $ret->product_id;
                        $linkedReturnsByProduct[$rPid] = ($linkedReturnsByProduct[$rPid] ?? 0) + (int) $ret->quantity;
                    }
                } elseif ($ret->product_id !== null) {
                    $rPid = (int) $ret->product_id;
                    $legacyUnlinkedReturnsByProduct[$rPid] = ($legacyUnlinkedReturnsByProduct[$rPid] ?? 0) + (int) $ret->quantity;
                }
            }

            $oldByProduct = [];
            $minDetailFloorSumByProduct = [];
            $minQtyByDetailId = [];
            foreach ($oldDetails as $od) {
                $pid = (int) $od->product_id;
                $q = (int) round((float) $od->quantity);
                $lineVal = Money::mul(Money::round($od->cost_price), $q, 6);
                if (! isset($oldByProduct[$pid])) {
                    $oldByProduct[$pid] = ['qty' => 0, 'total_value' => '0.000000'];
                }
                $oldByProduct[$pid]['qty'] += $q;
                $oldByProduct[$pid]['total_value'] = Money::add($oldByProduct[$pid]['total_value'], $lineVal, 6);

                $detailFloor = max((int) ($od->return_quantity ?? 0), $linkedReturnsByDetailId[$od->id] ?? 0);
                $minQtyByDetailId[$od->id] = $detailFloor;
                $minDetailFloorSumByProduct[$pid] = ($minDetailFloorSumByProduct[$pid] ?? 0) + $detailFloor;
            }

            // Pass 1: Normalize items, accumulate exact new values, and validate explicit detail_id bindings
            $existingById = $oldDetails->keyBy('id');
            $usedDetailIds = [];
            $newByProduct = [];
            $grandSubtotal = '0.00';
            $normalizedItems = [];

            foreach ($items as $item) {
                $pid = (int) ($item['product_id'] ?? 0);
                $qty = (int) ($item['quantity'] ?? 0);
                $cost = Money::round($item['cost_price'] ?? 0);
                if (! $products->has($pid) || $qty <= 0 || Money::cmp($cost, 0) < 0) {
                    throw new InvalidArgumentException('Invalid battery purchase item data.');
                }

                $rawDetailId = $item['id'] ?? ($item['detail_id'] ?? null);
                $detailId = ($rawDetailId !== null && $rawDetailId !== '') ? (int) $rawDetailId : null;
                $matchedDetail = null;
                if ($detailId !== null) {
                    if (! $existingById->has($detailId)) {
                        throw new InvalidArgumentException("Battery purchase detail #{$detailId} does not belong to this purchase.");
                    }
                    if (isset($usedDetailIds[$detailId])) {
                        throw new InvalidArgumentException("Duplicate battery purchase detail reference #{$detailId} is not allowed.");
                    }
                    $candidate = $existingById->get($detailId);
                    if ((int) $candidate->product_id !== $pid) {
                        throw new InvalidArgumentException("Battery purchase detail #{$detailId} cannot be reassigned to a different product.");
                    }
                    $usedDetailIds[$detailId] = true;
                    $matchedDetail = $candidate;
                }

                $sub = Money::mul($cost, $qty);
                $lineVal6 = Money::mul($cost, $qty, 6);
                $grandSubtotal = Money::add($grandSubtotal, $sub);

                if (! isset($newByProduct[$pid])) {
                    $newByProduct[$pid] = ['qty' => 0, 'total_value' => '0.000000'];
                }
                $newByProduct[$pid]['qty'] += $qty;
                $newByProduct[$pid]['total_value'] = Money::add($newByProduct[$pid]['total_value'], $lineVal6, 6);

                $normalizedItems[] = [
                    'detail_id' => $detailId,
                    'matched_detail' => $matchedDetail,
                    'product_id' => $pid,
                    'quantity' => $qty,
                    'cost_price' => $cost,
                    'subtotal' => $sub,
                ];
            }

            // Pass 2: Fallback matching by unused same-SKU detail for callers omitting detail_id
            foreach ($normalizedItems as &$line) {
                if ($line['matched_detail'] !== null) {
                    continue;
                }
                $fallback = $oldDetails->first(
                    fn ($od) => (int) $od->product_id === $line['product_id'] && ! isset($usedDetailIds[$od->id])
                );
                if ($fallback) {
                    $usedDetailIds[$fallback->id] = true;
                    $line['matched_detail'] = $fallback;
                }
            }
            unset($line);

            // Enforce per-detail return floor WITHOUT pooling across sibling lines (NEW-04)
            foreach ($normalizedItems as $line) {
                $matchedDetail = $line['matched_detail'];
                if ($matchedDetail !== null) {
                    $minDetailQty = $minQtyByDetailId[$matchedDetail->id] ?? 0;
                    if ($line['quantity'] < $minDetailQty) {
                        $pName = $products->get($line['product_id'])?->product_name ?? "#{$line['product_id']}";
                        throw new InvalidArgumentException("Cannot reduce battery '{$pName}' line below already returned quantity ({$minDetailQty}).");
                    }
                }
            }

            // Block deleting any existing detail with return_quantity > 0 or linked returns (NEW-04)
            foreach ($oldDetails as $od) {
                if (! isset($usedDetailIds[$od->id])) {
                    $detailFloor = $minQtyByDetailId[$od->id] ?? 0;
                    if ($detailFloor > 0 || ($linkedReturnsByDetailId[$od->id] ?? 0) > 0) {
                        $pName = $products->get((int) $od->product_id)?->product_name ?? "#{$od->product_id}";
                        throw new InvalidArgumentException("Cannot remove battery '{$pName}' line item because it has existing purchase returns.");
                    }
                }
            }

            foreach ($allProductIds as $pid) {
                $minProductRequired = max(
                    $minDetailFloorSumByProduct[$pid] ?? 0,
                    ($linkedReturnsByProduct[$pid] ?? 0) + ($legacyUnlinkedReturnsByProduct[$pid] ?? 0),
                );
                if (($newByProduct[$pid]['qty'] ?? 0) < $minProductRequired) {
                    $pName = $products->get($pid)?->product_name ?? "#{$pid}";
                    throw new InvalidArgumentException("Cannot reduce battery '{$pName}' below already returned quantity ({$minProductRequired}).");
                }
            }

            $deliveryCharge = Money::maxZero($data['delivery_charge'] ?? $purchase->delivery_charge ?? 0);
            $discountType = ($data['discount_type'] ?? $purchase->discount_type ?? 'fixed') === 'percent' ? 'percent' : 'fixed';
            $discountRate = $discountType === 'percent' ? Money::maxZero($data['discount_rate'] ?? 0) : null;
            $discountAmount = $discountType === 'percent'
                ? Money::min(Money::percent($grandSubtotal, $discountRate), $grandSubtotal)
                : Money::min(Money::maxZero($data['discount_amount'] ?? 0), $grandSubtotal);

            $returnAdj = Money::maxZero($purchase->return_adjustment_amount ?? 0);
            $netPayable = Money::maxZero(Money::sub(Money::add(Money::sub($grandSubtotal, $discountAmount), $deliveryCharge), $returnAdj));

            $existingLedgerPaid = Money::sum($payments->pluck('paid_amount'));
            $requestedPaid = isset($data['paid_amount']) ? Money::maxZero($data['paid_amount']) : $existingLedgerPaid;
            $date = Carbon::parse($data['date'] ?? $purchase->date)->toDateString();

            // NEW-06: Block edits leaving paid > netPayable
            if ($payments->count() > 1) {
                if (Money::cmp($requestedPaid, $existingLedgerPaid) !== 0) {
                    throw new InvalidArgumentException('Cannot directly overwrite paid amount when multiple payment installments exist.');
                }
                if (Money::cmp($existingLedgerPaid, $netPayable) > 0) {
                    throw new InvalidArgumentException("Cannot reduce battery purchase net payable (৳{$netPayable}) below already paid amount (৳{$existingLedgerPaid}).");
                }
            } else {
                if (Money::cmp($requestedPaid, $netPayable) > 0) {
                    throw new InvalidArgumentException("Paid amount (৳{$requestedPaid}) cannot exceed battery purchase net payable (৳{$netPayable}).");
                }
            }

            foreach ($allProductIds as $pid) {
                $product = $products->get($pid);
                $oldQty = $oldByProduct[$pid]['qty'] ?? 0;
                $oldTotalVal = $oldByProduct[$pid]['total_value'] ?? '0.000000';
                $newQty = $newByProduct[$pid]['qty'] ?? 0;
                $newTotalVal = $newByProduct[$pid]['total_value'] ?? '0.000000';

                $this->stockService->applyPurchaseValueDelta($product, $oldQty, $oldTotalVal, $newQty, $newTotalVal, $purchase->id);
            }

            // Reconcile battery_purchase_order_details IN-PLACE (preserving PKs & FK links)
            $keptIds = [];
            foreach ($normalizedItems as $line) {
                $matchedDetail = $line['matched_detail'];
                if ($matchedDetail !== null) {
                    $preservedReturnQty = $minQtyByDetailId[$matchedDetail->id] ?? (int) ($matchedDetail->return_quantity ?? 0);
                    $matchedDetail->update([
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                        'return_quantity' => $preservedReturnQty,
                        'cost_price' => $line['cost_price'],
                        'subtotal' => $line['subtotal'],
                    ]);
                    $keptIds[] = $matchedDetail->id;
                } else {
                    $created = BatteryPurchaseOrderDetail::create([
                        'purchase_id' => $purchase->id,
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                        'return_quantity' => 0,
                        'cost_price' => $line['cost_price'],
                        'subtotal' => $line['subtotal'],
                        'user_id' => $userId,
                    ]);
                    $keptIds[] = $created->id;
                }
            }
            $oldDetails->whereNotIn('id', $keptIds)->each->delete();

            // Persist payment updates and unconditionally recompute payment_status (NEW-06)
            $finalPaid = $payments->count() > 1 ? $existingLedgerPaid : $requestedPaid;
            $newDue = Money::maxZero(Money::sub($netPayable, $finalPaid));
            $paymentStatus = Money::cmp($newDue, 0) <= 0
                ? 'Fully Paid'
                : (Money::cmp($finalPaid, 0) > 0 ? 'Partial Paid' : 'Due');

            if ($payments->count() > 1) {
                $payments->last()->update(['payment_status' => $paymentStatus]);
            } elseif ($payments->count() === 1) {
                $first = $payments->first();
                $first->payment_status = $paymentStatus;
                $first->discount_amount = $discountAmount;
                if (Money::cmp($requestedPaid, $existingLedgerPaid) !== 0) {
                    $first->paid_amount = $requestedPaid;
                    $first->purchase_due_collection_date = $date;
                    $first->payment_method = $data['payment_method'] ?? $first->payment_method;
                }
                $first->save();
            } elseif (Money::cmp($requestedPaid, 0) > 0) {
                BatteryPurchasePaymentDetail::create([
                    'purchases_id' => $purchase->id,
                    'paid_amount' => $requestedPaid,
                    'discount_amount' => $discountAmount,
                    'payment_method' => $data['payment_method'] ?? 'Cash',
                    'payment_status' => $paymentStatus,
                    'purchase_due_collection_date' => $date,
                    'user_id' => $userId,
                ]);
            }

            $authoritativePaid = Money::sum(
                BatteryPurchasePaymentDetail::where('purchases_id', $purchase->id)->pluck('paid_amount')
            );
            $newDue = Money::maxZero(Money::sub($netPayable, $authoritativePaid));

            $oldAttachment = $purchase->attach_document;
            $newAttachment = ! empty($data['attach_document']) ? (string) $data['attach_document'] : $oldAttachment;

            $purchase->update([
                'supplier_id' => $targetSupplierId,
                'referance_no' => $data['referance_no'] ?? $purchase->referance_no,
                'date' => $date,
                'grand_subtotal' => $grandSubtotal,
                'delivery_charge' => $deliveryCharge,
                'discount_amount' => $discountAmount,
                'discount_type' => $discountType,
                'discount_rate' => $discountRate,
                'paid_amount' => $authoritativePaid,
                'due_amount' => $newDue,
                'purchase_payable_amount' => $newDue,
                'attach_document' => $newAttachment,
            ]);

            if (! empty($data['attach_document']) && $oldAttachment && $oldAttachment !== $newAttachment) {
                DB::afterCommit(fn () => $this->uploadService->delete($oldAttachment));
            }

            ActivityLogger::log('Update', 'Battery / Purchase', "Updated Battery purchase {$purchase->purchase_id}", ['purchase_id' => $purchase->id]);

            return $purchase->fresh(['supplier', 'orderDetails.product', 'paymentDetails']);
        });
    }

    /**
     * Canonical lock order: Supplier (Step 1) -> Purchase (Step 2) -> Payments (Step 4).
     */
    public function recordPayment(int $purchaseId, array $data, int $userId): BatteryPurchasePaymentDetail
    {
        $paidAmount = Money::maxZero($data['paid_amount'] ?? 0);
        $discountAmount = Money::maxZero($data['discount_amount'] ?? 0);

        if (Money::cmp(Money::add($paidAmount, $discountAmount), 0) <= 0) {
            throw new InvalidArgumentException('Payment or discount amount must be greater than zero.');
        }

        $peekSupplierId = BatteryPurchase::whereKey($purchaseId)->value('supplier_id');

        return DB::transaction(function () use ($purchaseId, $paidAmount, $discountAmount, $data, $userId, $peekSupplierId): BatteryPurchasePaymentDetail {
            // Step 1: Lock Supplier BEFORE Purchase
            if ($peekSupplierId) {
                BatterySupplier::whereKey((int) $peekSupplierId)->lockForUpdate()->first();
            }

            // Step 2: Lock Purchase
            $purchase = BatteryPurchase::lockForUpdate()->findOrFail($purchaseId);
            if ($purchase->supplier_id && (int) $purchase->supplier_id !== (int) $peekSupplierId) {
                BatterySupplier::whereKey((int) $purchase->supplier_id)->lockForUpdate()->first();
            }

            // Step 4: Lock Payments (id ASC)
            $existingPaid = Money::sum(
                BatteryPurchasePaymentDetail::where('purchases_id', $purchase->id)->orderBy('id')->lockForUpdate()->pluck('paid_amount')
            );

            $netTotal = $this->effectiveNetPayable($purchase);
            $currentDue = Money::maxZero(Money::sub($netTotal, $existingPaid));

            if (Money::cmp($currentDue, 0) <= 0) {
                throw new InvalidArgumentException("Battery purchase {$purchase->purchase_id} is already fully paid.");
            }

            $appliedDiscount = Money::min($discountAmount, $currentDue);
            $remainingAfterDisc = Money::sub($currentDue, $appliedDiscount);
            $appliedPaid = Money::min($paidAmount, $remainingAfterDisc);
            $newDue = Money::maxZero(Money::sub($remainingAfterDisc, $appliedPaid));
            $newTotalPaid = Money::add($existingPaid, $appliedPaid);
            $status = Money::cmp($newDue, 0) <= 0 ? 'Fully Paid' : 'Partial Paid';

            $payment = BatteryPurchasePaymentDetail::create([
                'purchases_id' => $purchase->id,
                'paid_amount' => $appliedPaid,
                'discount_amount' => $appliedDiscount,
                'payment_method' => $data['payment_method'] ?? 'Cash',
                'transaction_id' => $data['transaction_id'] ?? null,
                'payment_status' => $status,
                'purchase_due_collection_date' => Carbon::parse($data['date'] ?? now())->toDateString(),
                'user_id' => $userId,
            ]);

            $purchase->paid_amount = $newTotalPaid;
            $purchase->due_amount = $newDue;
            $purchase->purchase_payable_amount = $newDue;
            if (Money::cmp($appliedDiscount, 0) > 0) {
                $purchase->discount_amount = Money::add($purchase->discount_amount ?? 0, $appliedDiscount);
                // NEW-18: Convert percent discount to fixed so later update/split preserves settlement discount
                if ($purchase->discount_type === 'percent') {
                    $purchase->discount_type = 'fixed';
                    $purchase->discount_rate = null;
                }
            }
            $purchase->save();

            ActivityLogger::log(
                'Payment',
                'Battery / Purchase',
                "Recorded payment of ৳{$appliedPaid} (discount ৳{$appliedDiscount}) for Battery purchase {$purchase->purchase_id}",
                ['purchase_id' => $purchase->id, 'payment_id' => $payment->id],
            );

            return $payment;
        });
    }

    /**
     * Canonical lock order: Supplier (Step 1) -> Purchase (Step 2) -> Details (Step 3) -> Returns & Payments (Step 4) -> Products (Step 5).
     */
    public function delete(int $purchaseId): void
    {
        $peekSupplierId = BatteryPurchase::whereKey($purchaseId)->value('supplier_id');

        DB::transaction(function () use ($purchaseId, $peekSupplierId): void {
            // Step 1: Lock Supplier
            if ($peekSupplierId) {
                BatterySupplier::whereKey((int) $peekSupplierId)->lockForUpdate()->first();
            }

            // Step 2: Lock Purchase
            $purchase = BatteryPurchase::lockForUpdate()->findOrFail($purchaseId);
            if ($purchase->supplier_id && (int) $purchase->supplier_id !== (int) $peekSupplierId) {
                BatterySupplier::whereKey((int) $purchase->supplier_id)->lockForUpdate()->first();
            }

            // Step 3: Lock Details (id ASC)
            $details = BatteryPurchaseOrderDetail::where('purchase_id', $purchase->id)->orderBy('id')->lockForUpdate()->get();

            // Step 4: Lock Returns & Payments (id ASC)
            $returns = BatteryPurchaseReturn::where('purchase_id', $purchase->id)->orderBy('id')->lockForUpdate()->get();
            $payments = BatteryPurchasePaymentDetail::where('purchases_id', $purchase->id)->orderBy('id')->lockForUpdate()->get();

            if ($returns->isNotEmpty() || $details->contains(fn ($d) => (int) ($d->return_quantity ?? 0) > 0)) {
                throw new InvalidArgumentException("Cannot delete battery purchase {$purchase->purchase_id} because returns exist.");
            }

            if ($payments->count() > 1) {
                throw new InvalidArgumentException("Cannot delete battery purchase {$purchase->purchase_id} with multiple payment installments.");
            }

            // NEW-22: Block deleting purchases with subsequent-date payments or FIFO supplier due settlements
            $purchaseDate = $purchase->date ? Carbon::parse($purchase->date)->toDateString() : null;
            foreach ($payments as $pay) {
                $payDate = $pay->purchase_due_collection_date ? Carbon::parse($pay->purchase_due_collection_date)->toDateString() : null;
                if ($purchaseDate !== null && $payDate !== null && $payDate !== $purchaseDate) {
                    throw new InvalidArgumentException("Cannot delete battery purchase {$purchase->purchase_id} because payment was recorded on {$payDate} (different from purchase date {$purchaseDate}).");
                }
                if ($purchase->supplier_id) {
                    $hasFifoRow = BatterySupplierDueCollection::where('supplier_id', $purchase->supplier_id)
                        ->whereDate('payment_date', $payDate ?? $purchaseDate)
                        ->where('created_at', '>=', $purchase->created_at)
                        ->exists();
                    if ($hasFifoRow) {
                        throw new InvalidArgumentException("Cannot delete battery purchase {$purchase->purchase_id} because it was settled via supplier FIFO due collection.");
                    }
                }
            }

            // Step 5: Lock Products (id ASC)
            $productIds = $details->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $products = BatteryProduct::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($details as $detail) {
                $product = $products->get((int) $detail->product_id);
                if ($product) {
                    $netQty = max(0, (int) round((float) $detail->quantity) - (int) ($detail->return_quantity ?? 0));
                    $this->stockService->reverseForPurchaseDelete($product, $netQty, Money::round($detail->cost_price), $purchase->id);
                }
            }

            $purchaseCode = $purchase->purchase_id;
            $attachment = $purchase->attach_document;

            BatteryPurchasePaymentDetail::where('purchases_id', $purchase->id)->delete();
            BatteryPurchaseOrderDetail::where('purchase_id', $purchase->id)->delete();
            $purchase->delete();

            // NEW-22: Defer attachment removal until after transaction commit
            if ($attachment) {
                DB::afterCommit(fn () => $this->uploadService->delete($attachment));
            }

            ActivityLogger::log('Delete', 'Battery / Purchase', "Deleted Battery purchase {$purchaseCode}", ['purchase_id' => $purchaseId]);
        });
    }

    /**
     * Canonical lock order: Sequence (Step 0) -> Suppliers (Step 1, id ASC) -> Purchase (Step 2) -> Details (Step 3) -> Returns & Payments (Step 4).
     *
     * @param  list<int>  $detailIds
     */
    public function splitInvoice(int $sourcePurchaseId, array $detailIds, array $options, int $userId): BatteryPurchase
    {
        $detailIds = array_values(array_unique(array_map('intval', $detailIds)));
        if (count($detailIds) === 0) {
            throw new InvalidArgumentException('Select at least one battery item to split.');
        }

        $peekSupplierId = BatteryPurchase::whereKey($sourcePurchaseId)->value('supplier_id');
        $requestedSupplierId = isset($options['supplier_id']) && $options['supplier_id'] !== '' ? (int) $options['supplier_id'] : null;

        return DB::transaction(function () use ($sourcePurchaseId, $detailIds, $options, $userId, $peekSupplierId, $requestedSupplierId): BatteryPurchase {
            // Step 0: Allocate split purchase code atomically from document_sequences
            $newPurchaseCode = $this->generatePurchaseCode();

            // Step 1: Lock Suppliers (id ASC)
            $supplierIdsToLock = collect([$peekSupplierId, $requestedSupplierId])
                ->filter(fn ($id) => $id !== null && (int) $id > 0)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();
            $lockedSuppliers = ! empty($supplierIdsToLock)
                ? BatterySupplier::whereIn('id', $supplierIdsToLock)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            // Step 2: Lock Source Purchase header
            $source = BatteryPurchase::lockForUpdate()->findOrFail($sourcePurchaseId);
            $targetSupplierId = $requestedSupplierId ?? (int) $source->supplier_id;
            if ($targetSupplierId > 0 && ! $lockedSuppliers->has($targetSupplierId)) {
                $foundTarget = BatterySupplier::whereKey($targetSupplierId)->lockForUpdate()->first();
                if (! $foundTarget) {
                    throw new InvalidArgumentException("Target battery supplier #{$targetSupplierId} not found.");
                }
                $lockedSuppliers->put($targetSupplierId, $foundTarget);
            }

            // Step 3: Lock Purchase Order Details (id ASC)
            $allDetails = BatteryPurchaseOrderDetail::where('purchase_id', $source->id)->orderBy('id')->lockForUpdate()->get();

            // Step 4: Lock Purchase Returns & Payments (id ASC)
            $sourceReturns = BatteryPurchaseReturn::where('purchase_id', $source->id)->orderBy('id')->lockForUpdate()->get();
            $sourcePayments = BatteryPurchasePaymentDetail::where('purchases_id', $source->id)->orderBy('id')->lockForUpdate()->get();

            $selected = $allDetails->whereIn('id', $detailIds);
            $remaining = $allDetails->whereNotIn('id', $detailIds);

            if ($selected->isEmpty() || $remaining->isEmpty()) {
                throw new InvalidArgumentException('Split must move at least one item and retain at least one item.');
            }

            // NEW-22: Check battery_purchase_returns table directly in addition to detail.return_quantity
            $selectedIds = $selected->pluck('id')->map(fn ($id) => (int) $id)->all();
            $selectedProductIds = $selected->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->all();
            $hasSelectedTableReturns = $sourceReturns->contains(function ($ret) use ($selectedIds, $selectedProductIds) {
                if ($ret->purchase_order_detail_id !== null) {
                    return in_array((int) $ret->purchase_order_detail_id, $selectedIds, true);
                }

                return $ret->product_id !== null && in_array((int) $ret->product_id, $selectedProductIds, true);
            });
            if ($selected->contains(fn ($d) => (int) ($d->return_quantity ?? 0) > 0) || $hasSelectedTableReturns) {
                throw new InvalidArgumentException('Cannot split line items that have already been returned.');
            }

            $newSubtotal = Money::sum($selected->map(fn ($d) => Money::mul($d->cost_price, $d->quantity)));
            $remSubtotal = Money::sum($remaining->map(fn ($d) => Money::mul($d->cost_price, $d->quantity)));

            $newDiscType = ($options['new_discount_type'] ?? 'fixed') === 'percent' ? 'percent' : 'fixed';
            $newDiscRate = $newDiscType === 'percent' ? Money::maxZero($options['new_discount_rate'] ?? 0) : null;
            $newDiscount = $newDiscType === 'percent'
                ? Money::min(Money::percent($newSubtotal, $newDiscRate), $newSubtotal)
                : Money::min(Money::maxZero($options['new_discount_amount'] ?? 0), $newSubtotal);
            $newNetPayable = Money::maxZero(Money::sub($newSubtotal, $newDiscount));

            $sourceTotalBefore = Money::round($source->grand_subtotal ?? 0);
            $remDiscType = ($options['original_discount_type'] ?? $source->discount_type ?? 'fixed') === 'percent' ? 'percent' : 'fixed';
            if (isset($options['original_discount_amount']) || isset($options['original_discount_rate'])) {
                $remDiscRate = $remDiscType === 'percent' ? Money::maxZero($options['original_discount_rate'] ?? 0) : null;
                $remDiscount = $remDiscType === 'percent'
                    ? Money::min(Money::percent($remSubtotal, $remDiscRate), $remSubtotal)
                    : Money::min(Money::maxZero($options['original_discount_amount'] ?? 0), $remSubtotal);
            } elseif ($remDiscType === 'percent' && Money::cmp($source->discount_rate ?? 0, 0) > 0) {
                $remDiscRate = Money::round($source->discount_rate);
                $remDiscount = Money::min(Money::percent($remSubtotal, $remDiscRate), $remSubtotal);
            } else {
                $remDiscRate = null;
                $ratio = Money::cmp($sourceTotalBefore, 0) > 0 ? Money::div($remSubtotal, $sourceTotalBefore, 6) : '0';
                $remDiscount = Money::min(Money::mul($source->discount_amount ?? 0, $ratio), $remSubtotal);
            }

            $sourceDelivery = Money::maxZero($source->delivery_charge ?? 0);
            $sourceReturnAdj = Money::maxZero($source->return_adjustment_amount ?? 0);
            $remNetPayable = Money::maxZero(Money::sub(Money::add(Money::sub($remSubtotal, $remDiscount), $sourceDelivery), $sourceReturnAdj));

            $historicalPaid = $sourcePayments->isNotEmpty()
                ? Money::sum($sourcePayments->pluck('paid_amount'))
                : Money::maxZero($source->paid_amount ?? 0);

            $combinedPayable = Money::add($remNetPayable, $newNetPayable);

            // NEW-05: Reject split whenever combined post-split payable drops below already settled cash payments
            if (Money::cmp($combinedPayable, $historicalPaid) < 0) {
                throw new InvalidArgumentException(
                    "Combined post-split payable (৳{$combinedPayable}) cannot be less than already paid amount (৳{$historicalPaid})."
                );
            }

            if (Money::cmp($combinedPayable, 0) <= 0 || Money::cmp($historicalPaid, 0) <= 0) {
                $newPaid = '0.00';
                $remPaid = '0.00';
            } elseif (Money::cmp($historicalPaid, $combinedPayable) === 0) {
                $newPaid = $newNetPayable;
                $remPaid = $remNetPayable;
            } else {
                $share = Money::div($newNetPayable, $combinedPayable, 6);
                $newPaid = Money::min(Money::mul($historicalPaid, $share), $newNetPayable);
                $remPaid = Money::maxZero(Money::sub($historicalPaid, $newPaid));
                if (Money::cmp($remPaid, $remNetPayable) > 0) {
                    $excess = Money::sub($remPaid, $remNetPayable);
                    $remPaid = $remNetPayable;
                    $newPaid = Money::min(Money::add($newPaid, $excess), $newNetPayable);
                }
            }

            $newDue = Money::maxZero(Money::sub($newNetPayable, $newPaid));
            $remDue = Money::maxZero(Money::sub($remNetPayable, $remPaid));
            $splitDate = Carbon::parse($options['date'] ?? $source->date ?? now())->toDateString();

            $newPurchase = BatteryPurchase::create([
                'purchase_id' => $newPurchaseCode,
                'referance_no' => $options['referance_no'] ?? $source->referance_no,
                'supplier_id' => $targetSupplierId,
                'date' => $splitDate,
                'grand_subtotal' => $newSubtotal,
                'delivery_charge' => '0.00',
                'discount_amount' => $newDiscount,
                'discount_type' => $newDiscType,
                'discount_rate' => $newDiscRate,
                'return_adjustment_amount' => '0.00',
                'paid_amount' => $newPaid,
                'due_amount' => $newDue,
                'purchase_payable_amount' => $newDue,
                'user_id' => $userId,
            ]);

            BatteryPurchaseOrderDetail::whereIn('id', $selectedIds)
                ->update(['purchase_id' => $newPurchase->id]);

            // NEW-22: Preserve original payment date & transaction_id on split payment row
            if (Money::cmp($newPaid, 0) > 0) {
                $firstSourcePay = $sourcePayments->first();
                $origPayDate = $firstSourcePay?->purchase_due_collection_date
                    ? Carbon::parse($firstSourcePay->purchase_due_collection_date)->toDateString()
                    : $splitDate;

                BatteryPurchasePaymentDetail::create([
                    'purchases_id' => $newPurchase->id,
                    'paid_amount' => $newPaid,
                    'discount_amount' => $newDiscount,
                    'payment_method' => $firstSourcePay?->payment_method ?? 'Cash',
                    'transaction_id' => $firstSourcePay?->transaction_id,
                    'payment_status' => Money::cmp($newDue, 0) <= 0 ? 'Fully Paid' : 'Partial Paid',
                    'purchase_due_collection_date' => $origPayDate,
                    'user_id' => $userId,
                ]);
            }

            // Reconcile source payment ledger without leaving zombie 0.00 'Fully Paid' rows (NEW-22)
            $remainingToKeep = $remPaid;
            $survivingSourcePays = [];
            foreach ($sourcePayments as $payRow) {
                if (Money::cmp($remainingToKeep, 0) <= 0) {
                    $payRow->delete();

                    continue;
                }
                $keep = Money::min(Money::maxZero($payRow->paid_amount), $remainingToKeep);
                if (Money::cmp($keep, 0) <= 0) {
                    $payRow->delete();

                    continue;
                }
                $payRow->paid_amount = $keep;
                $payRow->payment_status = 'Partial Paid';
                $payRow->save();
                $survivingSourcePays[] = $payRow;
                $remainingToKeep = Money::maxZero(Money::sub($remainingToKeep, $keep));
            }
            if (! empty($survivingSourcePays)) {
                $lastSurviving = $survivingSourcePays[count($survivingSourcePays) - 1];
                if (Money::cmp($remainingToKeep, 0) > 0) {
                    $lastSurviving->paid_amount = Money::add($lastSurviving->paid_amount, $remainingToKeep);
                }
                $lastSurviving->payment_status = Money::cmp($remDue, 0) <= 0 ? 'Fully Paid' : 'Partial Paid';
                $lastSurviving->save();
            }

            $source->update([
                'grand_subtotal' => $remSubtotal,
                'discount_amount' => $remDiscount,
                'discount_type' => $remDiscType,
                'discount_rate' => $remDiscRate,
                'paid_amount' => $remPaid,
                'due_amount' => $remDue,
                'purchase_payable_amount' => $remDue,
            ]);

            ActivityLogger::log(
                'Split',
                'Battery / Purchase',
                "Split Battery purchase {$source->purchase_id} -> created {$newPurchase->purchase_id}",
                ['source_purchase_id' => $source->id, 'new_purchase_id' => $newPurchase->id],
            );

            return $newPurchase->fresh(['supplier', 'orderDetails.product', 'paymentDetails']);
        });
    }

    public function effectiveNetPayable(BatteryPurchase $purchase): string
    {
        $gross = Money::sub($purchase->grand_subtotal ?? 0, $purchase->discount_amount ?? 0);
        $withDelivery = Money::add($gross, $purchase->delivery_charge ?? 0);

        return Money::maxZero(Money::sub($withDelivery, $purchase->return_adjustment_amount ?? 0));
    }

    private function generatePurchaseCode(): string
    {
        return $this->sequenceService->nextFormatted('battery_purchase', '#PurID', 5, 'battery_purchases', 'purchase_id');
    }
}
