<?php

namespace App\Services\Battery;

use App\Models\Battery\BatteryCustomer;
use App\Models\Battery\BatteryOrder;
use App\Models\Battery\BatteryOrderDetail;
use App\Models\Battery\BatteryOrderPaymentDetail;
use App\Models\Battery\BatteryProduct;
use App\Models\Battery\BatteryProductReturn;
use App\Services\Shared\ActivityLogger;
use App\Services\Shared\DocumentSequenceService;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * 100% Isolated Battery Sales & Invoice Service.
 * Fixes FIN-08 (fatal Schema crash), FIN-13 (full-edit wipes), and missing stock locks.
 */
class BatterySalesService
{
    private readonly DocumentSequenceService $sequenceService;

    public function __construct(
        private readonly BatteryStockService $stockService,
        ?DocumentSequenceService $sequenceService = null,
    ) {
        $this->sequenceService = $sequenceService ?? app(DocumentSequenceService::class);
    }

    /**
     * Canonical lock order: Sequence (Step 0) -> Customer (Step 1) -> Products (Step 5).
     */
    public function createOrder(array $data, int $userId): BatteryOrder
    {
        $items = array_values($data['items'] ?? []);
        if (count($items) === 0) {
            throw new InvalidArgumentException('Battery POS cart cannot be empty.');
        }

        return DB::transaction(function () use ($data, $items, $userId): BatteryOrder {
            // Step 0: Allocate order number atomically from document_sequences
            $orderNo = $this->generateOrderNo();

            // Step 1: Lock Customer
            $customer = BatteryCustomer::lockForUpdate()->findOrFail($data['customer_id']);

            // Step 5: Lock Products (id ASC)
            $productIds = collect($items)->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $products = BatteryProduct::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $neededByProduct = [];
            foreach ($items as $item) {
                $pid = (int) $item['product_id'];
                $qty = (int) $item['quantity'];
                if ($qty <= 0 || ! $products->has($pid)) {
                    throw new InvalidArgumentException('Invalid battery POS cart item.');
                }
                $neededByProduct[$pid] = ($neededByProduct[$pid] ?? 0) + $qty;
            }

            foreach ($neededByProduct as $pid => $needed) {
                $product = $products->get($pid);
                $avail = (int) round((float) ($product->quantity ?? 0));
                if ($avail < $needed) {
                    throw new InvalidArgumentException("Insufficient battery stock for '{$product->product_name}'. Available: {$avail}, Requested: {$needed}.");
                }
            }

            $subTotal = '0.00';
            $normalizedItems = [];
            foreach ($items as $item) {
                $product = $products->get((int) $item['product_id']);
                $qty = (int) $item['quantity'];
                $sellPrice = Money::maxZero($item['selling_price'] ?? $product->sell_price ?? 0);
                $costPrice = Money::round($product->cost_price ?? 0);
                $subTotal = Money::add($subTotal, Money::mul($sellPrice, $qty));
                $normalizedItems[] = [
                    'product' => $product,
                    'quantity' => $qty,
                    'price' => $costPrice,
                    'selling_price' => $sellPrice,
                ];
            }

            $deliveryCharge = Money::maxZero($data['delivery_charge'] ?? 0);
            $discountType = ($data['discount_type'] ?? 'fixed') === 'percent' ? 'percent' : 'fixed';
            $discountRate = $discountType === 'percent' ? Money::maxZero($data['discount_rate'] ?? 0) : null;
            $baseDiscount = $discountType === 'percent'
                ? Money::min(Money::percent($subTotal, $discountRate), $subTotal)
                : Money::min(Money::maxZero($data['discount_amount'] ?? 0), $subTotal);

            $payableAfterBaseDisc = Money::maxZero(Money::add(Money::sub($subTotal, $baseDiscount), $deliveryCharge));
            $exchangeAmount = Money::min(Money::maxZero($data['exchange_amount'] ?? 0), $payableAfterBaseDisc);

            // Fold verified exchange credit into order discount_amount so stored totals match POS preview & reconciliation 1:1 (NEW-28).
            $discountAmount = Money::add($baseDiscount, $exchangeAmount);
            if (Money::cmp($exchangeAmount, 0) > 0 && $discountType === 'percent') {
                $discountType = 'fixed';
                $discountRate = null;
            }

            $netPayable = Money::maxZero(Money::add(Money::sub($subTotal, $discountAmount), $deliveryCharge));
            $paidAmount = Money::min(Money::maxZero($data['paid_amount'] ?? 0), $netPayable);
            $dueAmount = Money::maxZero(Money::sub($netPayable, $paidAmount));

            $prevOrdersDue = Money::sum(BatteryOrder::where('customer_id', $customer->id)->pluck('due_amount'));
            $previousDueSnapshot = Money::add($customer->previous_due_amount ?? 0, $prevOrdersDue);

            $invoiceDate = Carbon::parse($data['invoice_date'] ?? now())->toDateString();

            $order = BatteryOrder::create([
                'order_no' => $orderNo,
                'customer_id' => $customer->id,
                'sub_total' => $subTotal,
                'delivery_charge' => $deliveryCharge,
                'discount_amount' => $discountAmount,
                'discount_type' => $discountType,
                'discount_rate' => $discountRate,
                'return_adjustment_amount' => '0.00',
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'previous_due_amount' => $previousDueSnapshot,
                'order_note' => $data['order_note'] ?? null,
                'invoice_date' => $invoiceDate,
                'user_id' => $userId,
            ]);

            foreach ($normalizedItems as $line) {
                BatteryOrderDetail::create([
                    'order_id' => $order->id,
                    'product_id' => $line['product']->id,
                    'quantity' => (string) $line['quantity'],
                    'return_quantity' => 0,
                    'price' => $line['price'],
                    'selling_price' => $line['selling_price'],
                    'user_id' => $userId,
                ]);

                $this->stockService->deduct($line['product'], $line['quantity'], 'Battery sale');
            }

            $paymentStatus = Money::cmp($dueAmount, 0) <= 0
                ? 'Paid'
                : (Money::cmp($paidAmount, 0) > 0 ? 'Partial Paid' : 'Due');

            BatteryOrderPaymentDetail::create([
                'order_id' => $order->id,
                'paid_amount' => $paidAmount,
                'discount_amount' => '0.00',
                'payment_method' => $data['payment_method'] ?? 'Cash',
                'transaction_id' => $data['transaction_id'] ?? null,
                'payment_status' => $paymentStatus,
                'due_collection_date' => $invoiceDate,
                'user_id' => $userId,
            ]);

            ActivityLogger::log(
                'Sale',
                'Battery / POS',
                "Created Battery invoice {$order->order_no} for '{$customer->customer_name}' (Net: ৳{$netPayable}, Paid: ৳{$paidAmount}, Due: ৳{$dueAmount})",
                ['order_id' => $order->id, 'order_no' => $order->order_no],
            );

            return $order->fresh(['customer', 'details.product', 'payments']);
        });
    }

    /**
     * Canonical lock order: Customer (Step 1) -> Order (Step 2).
     */
    public function recordDirectPayment(int $orderId, array $data, int $userId): BatteryOrderPaymentDetail
    {
        $paidAmount = Money::maxZero($data['paid_amount'] ?? 0);
        $discountAmount = Money::maxZero($data['discount_amount'] ?? 0);

        if (Money::cmp(Money::add($paidAmount, $discountAmount), 0) <= 0) {
            throw new InvalidArgumentException('Payment or discount amount must be greater than zero.');
        }

        $peekCustomerId = BatteryOrder::whereKey($orderId)->value('customer_id');

        return DB::transaction(function () use ($orderId, $paidAmount, $discountAmount, $data, $userId, $peekCustomerId): BatteryOrderPaymentDetail {
            // Step 1: Lock Party (customer) BEFORE order header
            if ($peekCustomerId) {
                BatteryCustomer::whereKey((int) $peekCustomerId)->lockForUpdate()->first();
            }

            // Step 2: Lock Order header
            $order = BatteryOrder::lockForUpdate()->findOrFail($orderId);
            if ($order->customer_id && (int) $order->customer_id !== (int) $peekCustomerId) {
                BatteryCustomer::whereKey((int) $order->customer_id)->lockForUpdate()->first();
            }

            $currentDue = Money::maxZero($order->due_amount ?? 0);

            if (Money::cmp($currentDue, 0) <= 0) {
                throw new InvalidArgumentException("Battery invoice {$order->order_no} has no remaining due.");
            }

            $appliedDiscount = Money::min($discountAmount, $currentDue);
            $afterDisc = Money::sub($currentDue, $appliedDiscount);
            $appliedPaid = Money::min($paidAmount, $afterDisc);
            $newDue = Money::maxZero(Money::sub($afterDisc, $appliedPaid));
            $newPaid = Money::add($order->paid_amount ?? 0, $appliedPaid);
            $status = Money::cmp($newDue, 0) <= 0 ? 'Paid' : 'Partial Paid';

            $payment = BatteryOrderPaymentDetail::create([
                'order_id' => $order->id,
                'paid_amount' => $appliedPaid,
                'discount_amount' => $appliedDiscount,
                'payment_method' => $data['payment_method'] ?? 'Cash',
                'transaction_id' => $data['transaction_id'] ?? null,
                'payment_status' => $status,
                'due_collection_date' => Carbon::parse($data['date'] ?? now())->toDateString(),
                'user_id' => $userId,
            ]);

            $order->paid_amount = $newPaid;
            $order->due_amount = $newDue;
            $order->save();

            ActivityLogger::log(
                'Payment',
                'Battery / Invoice',
                "Collected ৳{$appliedPaid} (discount ৳{$appliedDiscount}) on Battery invoice {$order->order_no}",
                ['order_id' => $order->id, 'payment_id' => $payment->id],
            );

            return $payment;
        });
    }

    /**
     * Canonical lock order: Customers (Step 1, id ASC) -> Order (Step 2) -> Details (Step 3) -> Returns & Payments (Step 4) -> Products (Step 5).
     */
    public function updateFullInvoice(int $orderId, array $data, int $userId): BatteryOrder
    {
        $items = array_values($data['items'] ?? []);
        if (count($items) === 0) {
            throw new InvalidArgumentException('Battery invoice must contain at least one product.');
        }

        $peekCustomerId = BatteryOrder::whereKey($orderId)->value('customer_id');
        $requestedCustomerId = isset($data['customer_id']) && $data['customer_id'] !== '' ? (int) $data['customer_id'] : null;

        return DB::transaction(function () use ($orderId, $data, $items, $userId, $peekCustomerId, $requestedCustomerId): BatteryOrder {
            // Step 1: Lock Party rows (old & new customers) in ascending ID order
            $customerIdsToLock = collect([$peekCustomerId, $requestedCustomerId])
                ->filter(fn ($id) => $id !== null && (int) $id > 0)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();
            $lockedCustomers = ! empty($customerIdsToLock)
                ? BatteryCustomer::whereIn('id', $customerIdsToLock)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            // Step 2: Lock Order header
            $order = BatteryOrder::lockForUpdate()->findOrFail($orderId);
            $targetCustomerId = $requestedCustomerId ?? (int) $order->customer_id;

            if ($targetCustomerId > 0 && ! $lockedCustomers->has($targetCustomerId)) {
                $foundTarget = BatteryCustomer::whereKey($targetCustomerId)->lockForUpdate()->first();
                if (! $foundTarget) {
                    throw new InvalidArgumentException("Target battery customer #{$targetCustomerId} not found.");
                }
                $lockedCustomers->put($targetCustomerId, $foundTarget);
            }
            if ($targetCustomerId <= 0 || ! $lockedCustomers->has($targetCustomerId)) {
                throw new InvalidArgumentException('Valid battery customer is required for invoice.');
            }
            if ($order->customer_id && ! $lockedCustomers->has((int) $order->customer_id)) {
                BatteryCustomer::whereKey((int) $order->customer_id)->lockForUpdate()->first();
            }

            // Step 3: Lock Order Details (id ASC)
            $oldDetails = BatteryOrderDetail::where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();

            // Step 4: Lock Returns & Payments (id ASC)
            $returns = BatteryProductReturn::where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            $payments = BatteryOrderPaymentDetail::where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();

            // NEW-22: Block customer reassignment when sales returns exist
            $hasAnyReturns = $returns->isNotEmpty()
                || $oldDetails->contains(fn ($d) => (int) ($d->return_quantity ?? 0) > 0);
            if ((int) $order->customer_id !== $targetCustomerId && $hasAnyReturns) {
                throw new InvalidArgumentException('Cannot change battery invoice customer when sales returns exist for this invoice.');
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
                if ($ret->order_detail_id !== null) {
                    $did = (int) $ret->order_detail_id;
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

            $oldQtyByProduct = [];
            $minDetailFloorSumByProduct = [];
            $minQtyByDetailId = [];
            foreach ($oldDetails as $od) {
                $pid = (int) $od->product_id;
                $oldQtyByProduct[$pid] = ($oldQtyByProduct[$pid] ?? 0) + (int) round((float) $od->quantity);
                $detailFloor = max((int) ($od->return_quantity ?? 0), $linkedReturnsByDetailId[$od->id] ?? 0);
                $minQtyByDetailId[$od->id] = $detailFloor;
                $minDetailFloorSumByProduct[$pid] = ($minDetailFloorSumByProduct[$pid] ?? 0) + $detailFloor;
            }

            // Pass 1: Normalize items and validate explicit detail_id bindings (NEW-03 + NEW-16)
            $existingById = $oldDetails->keyBy('id');
            $usedDetailIds = [];
            $newQtyByProduct = [];
            $subTotal = '0.00';
            $normalizedItems = [];

            foreach ($items as $item) {
                $pid = (int) ($item['product_id'] ?? 0);
                $qty = (int) ($item['quantity'] ?? 0);
                $sellPrice = Money::maxZero($item['selling_price'] ?? 0);
                if ($qty <= 0) {
                    throw new InvalidArgumentException('Invalid battery invoice item quantity.');
                }

                $detailId = isset($item['id']) && $item['id'] !== '' && $item['id'] !== null ? (int) $item['id'] : null;
                $matchedDetail = null;
                if ($detailId !== null) {
                    if (! $existingById->has($detailId)) {
                        throw new InvalidArgumentException("Battery invoice detail #{$detailId} does not belong to this invoice.");
                    }
                    if (isset($usedDetailIds[$detailId])) {
                        throw new InvalidArgumentException("Duplicate battery invoice detail reference #{$detailId} is not allowed.");
                    }
                    $candidate = $existingById->get($detailId);
                    if ((int) $candidate->product_id !== $pid) {
                        throw new InvalidArgumentException("Battery invoice detail #{$detailId} cannot be reassigned to a different product.");
                    }
                    $usedDetailIds[$detailId] = true;
                    $matchedDetail = $candidate;
                }

                $product = $products->get($pid);
                if (! $product) {
                    if ($matchedDetail === null || $qty !== (int) round((float) $matchedDetail->quantity)) {
                        throw new InvalidArgumentException("Deleted battery product (#{$pid}) no longer exists in the catalog; its line quantity cannot be added or modified.");
                    }
                    $costPrice = Money::round($matchedDetail->price ?? 0);
                } else {
                    // NEW-16: Never trust client-supplied COGS ('price'); resolve strictly from DB.
                    $costPrice = Money::round($product->cost_price ?? 0);
                }

                $newQtyByProduct[$pid] = ($newQtyByProduct[$pid] ?? 0) + $qty;
                $subTotal = Money::add($subTotal, Money::mul($sellPrice, $qty));

                $normalizedItems[] = [
                    'detail_id' => $detailId,
                    'matched_detail' => $matchedDetail,
                    'product_id' => $pid,
                    'quantity' => $qty,
                    'price' => $costPrice,
                    'selling_price' => $sellPrice,
                ];
            }

            // Pass 2: Fallback matching for lines without explicit detail_id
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

            // Enforce per-detail return floor WITHOUT pooling across sibling lines (NEW-03)
            foreach ($normalizedItems as $line) {
                $matchedDetail = $line['matched_detail'];
                if ($matchedDetail !== null) {
                    $minDetailQty = $minQtyByDetailId[$matchedDetail->id] ?? 0;
                    if ($line['quantity'] < $minDetailQty) {
                        $pName = $products->get($line['product_id'])?->product_name ?? "#{$line['product_id']}";
                        throw new InvalidArgumentException("Cannot reduce '{$pName}' line below already returned quantity ({$minDetailQty}).");
                    }
                }
            }

            // Block deleting any existing detail with return_quantity > 0 or linked returns (NEW-03)
            foreach ($oldDetails as $od) {
                if (! isset($usedDetailIds[$od->id])) {
                    $detailFloor = $minQtyByDetailId[$od->id] ?? 0;
                    if ($detailFloor > 0 || ($linkedReturnsByDetailId[$od->id] ?? 0) > 0) {
                        $pName = $products->get((int) $od->product_id)?->product_name ?? "#{$od->product_id}";
                        throw new InvalidArgumentException("Cannot remove '{$pName}' line item because it has existing sales returns.");
                    }
                }
            }

            // Enforce aggregate product-level return protection (including legacy unlinked returns)
            foreach ($allProductIds as $pid) {
                $minProductRequired = max(
                    $minDetailFloorSumByProduct[$pid] ?? 0,
                    ($linkedReturnsByProduct[$pid] ?? 0) + ($legacyUnlinkedReturnsByProduct[$pid] ?? 0),
                );
                $proposed = $newQtyByProduct[$pid] ?? 0;
                if ($proposed < $minProductRequired) {
                    $pName = $products->get($pid)?->product_name ?? "#{$pid}";
                    throw new InvalidArgumentException("Cannot reduce '{$pName}' below already returned quantity ({$minProductRequired}).");
                }
            }

            $deliveryCharge = Money::maxZero($data['delivery_charge'] ?? $order->delivery_charge ?? 0);
            $discountType = ($data['discount_type'] ?? $order->discount_type ?? 'fixed') === 'percent' ? 'percent' : 'fixed';
            $discountRate = $discountType === 'percent' ? Money::maxZero($data['discount_rate'] ?? 0) : null;
            $discountAmount = $discountType === 'percent'
                ? Money::min(Money::percent($subTotal, $discountRate), $subTotal)
                : Money::min(Money::maxZero($data['discount_amount'] ?? 0), $subTotal);
            $returnAdj = Money::maxZero($order->return_adjustment_amount ?? 0);

            $existingPaid = Money::sum($payments->pluck('paid_amount'));
            $collectionDiscounts = Money::sum($payments->pluck('discount_amount'));

            // NEW-21: Guard legacy single-payment duplicate discount from double-subtraction
            if ($payments->count() === 1) {
                $onlyPay = $payments->first();
                $payDisc = Money::maxZero($onlyPay->discount_amount ?? 0);
                $origOrderDisc = Money::maxZero($order->discount_amount ?? 0);
                if (Money::cmp($payDisc, 0) > 0 && Money::cmp($payDisc, $origOrderDisc) === 0) {
                    $origSingleDiscDue = Money::maxZero(
                        Money::sub(
                            Money::sub(
                                Money::add(Money::sub(Money::round($order->sub_total ?? 0), $origOrderDisc), Money::maxZero($order->delivery_charge ?? 0)),
                                $returnAdj,
                            ),
                            $existingPaid,
                        )
                    );
                    if (Money::cmp($origSingleDiscDue, Money::maxZero($order->due_amount ?? 0)) === 0) {
                        $collectionDiscounts = '0.00';
                    }
                }
            }

            $netPayable = Money::maxZero(
                Money::sub(Money::add(Money::sub($subTotal, $discountAmount), $deliveryCharge), Money::add($returnAdj, $collectionDiscounts))
            );

            $requestedPaid = isset($data['paid_amount']) ? Money::maxZero($data['paid_amount']) : $existingPaid;
            $invoiceDate = Carbon::parse($data['invoice_date'] ?? $order->invoice_date ?? now())->toDateString();

            // NEW-06: Block edits leaving paid > netPayable
            if ($payments->count() > 1) {
                if (Money::cmp($requestedPaid, $existingPaid) !== 0) {
                    throw new InvalidArgumentException('Cannot overwrite paid amount directly when multiple payment entries exist.');
                }
                if (Money::cmp($existingPaid, $netPayable) > 0) {
                    throw new InvalidArgumentException("Cannot reduce battery invoice net payable (৳{$netPayable}) below already collected payments (৳{$existingPaid}).");
                }
            } else {
                if (Money::cmp($requestedPaid, $netPayable) > 0) {
                    throw new InvalidArgumentException("Paid amount (৳{$requestedPaid}) cannot exceed battery invoice net payable (৳{$netPayable}).");
                }
            }

            foreach ($allProductIds as $pid) {
                $oldQty = $oldQtyByProduct[$pid] ?? 0;
                $proposed = $newQtyByProduct[$pid] ?? 0;
                $stockDelta = $oldQty - $proposed;
                if ($stockDelta !== 0 && ! $products->has($pid)) {
                    throw new InvalidArgumentException("Cannot modify or remove deleted battery product (#{$pid}) on this invoice because the product record no longer exists.");
                }
                if ($stockDelta < 0) {
                    $this->stockService->deduct($products->get($pid), abs($stockDelta), 'Battery invoice edit');
                } elseif ($stockDelta > 0) {
                    $this->stockService->restore($products->get($pid), $stockDelta);
                }
            }

            $keptIds = [];
            foreach ($normalizedItems as $line) {
                $matchedDetail = $line['matched_detail'];
                if ($matchedDetail !== null) {
                    $preservedCost = Money::round($matchedDetail->price ?? $line['price']);
                    $preservedReturnQty = $minQtyByDetailId[$matchedDetail->id] ?? (int) ($matchedDetail->return_quantity ?? 0);
                    $matchedDetail->update([
                        'product_id' => $line['product_id'],
                        'quantity' => (string) $line['quantity'],
                        'return_quantity' => $preservedReturnQty,
                        'price' => $preservedCost,
                        'selling_price' => $line['selling_price'],
                    ]);
                    $keptIds[] = $matchedDetail->id;
                } else {
                    $created = BatteryOrderDetail::create([
                        'order_id' => $order->id,
                        'product_id' => $line['product_id'],
                        'quantity' => (string) $line['quantity'],
                        'return_quantity' => 0,
                        'price' => $line['price'],
                        'selling_price' => $line['selling_price'],
                        'user_id' => $userId,
                    ]);
                    $keptIds[] = $created->id;
                }
            }
            $oldDetails->whereNotIn('id', $keptIds)->each->delete();

            // Persist payment updates and unconditionally recompute payment_status (NEW-06)
            $finalPaid = $payments->count() > 1 ? $existingPaid : $requestedPaid;
            $finalDue = Money::maxZero(Money::sub($netPayable, $finalPaid));
            $paymentStatus = Money::cmp($finalDue, 0) <= 0
                ? 'Paid'
                : (Money::cmp($finalPaid, 0) > 0 ? 'Partial Paid' : 'Due');

            if ($payments->count() > 1) {
                $payments->last()->update(['payment_status' => $paymentStatus]);
            } elseif ($payments->count() === 1) {
                $payUpdate = ['payment_status' => $paymentStatus];
                if (Money::cmp($requestedPaid, $existingPaid) !== 0) {
                    $payUpdate['paid_amount'] = $requestedPaid;
                    $payUpdate['due_collection_date'] = $invoiceDate;
                }
                $payments->first()->update($payUpdate);
            } elseif (Money::cmp($requestedPaid, 0) > 0) {
                BatteryOrderPaymentDetail::create([
                    'order_id' => $order->id,
                    'paid_amount' => $requestedPaid,
                    'discount_amount' => '0.00',
                    'payment_method' => $data['payment_method'] ?? 'Cash',
                    'payment_status' => $paymentStatus,
                    'due_collection_date' => $invoiceDate,
                    'user_id' => $userId,
                ]);
            }

            $finalPaid = Money::sum(BatteryOrderPaymentDetail::where('order_id', $order->id)->pluck('paid_amount'));
            $finalDue = Money::maxZero(Money::sub($netPayable, $finalPaid));

            $order->update([
                'customer_id' => $targetCustomerId,
                'invoice_date' => $invoiceDate,
                'sub_total' => $subTotal,
                'delivery_charge' => $deliveryCharge,
                'discount_amount' => $discountAmount,
                'discount_type' => $discountType,
                'discount_rate' => $discountRate,
                'paid_amount' => $finalPaid,
                'due_amount' => $finalDue,
                'order_note' => $data['order_note'] ?? $order->order_note,
            ]);

            ActivityLogger::log('Update', 'Battery / Invoice', "Edited Battery invoice {$order->order_no}", ['order_id' => $order->id]);

            return $order->fresh(['customer', 'details.product', 'payments']);
        });
    }

    private function generateOrderNo(): string
    {
        return $this->sequenceService->nextFormatted('battery_order', '#BAT-INV', 5, 'battery_orders', 'order_no');
    }
}
