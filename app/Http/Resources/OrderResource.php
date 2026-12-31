<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ServiceType;
use App\Models\Order;
use App\Services\TaxService;
use App\Services\UpiPaymentService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->status instanceof OrderStatus ? $this->status->value : $this->status;
        $serviceType = $this->service_type instanceof ServiceType ? $this->service_type : ServiceType::tryFrom((string) $this->service_type);
        $serviceType ??= ServiceType::default();

        $paymentMethod = $this->payment_method instanceof PaymentMethod
            ? $this->payment_method
            : PaymentMethod::tryFrom((string) $this->payment_method);

        return [
            'id' => $this->uuid,
            'token' => $this->token,
            // The order's number of the day at the shop (1, 2, 3...).
            'serial' => $this->serial,
            'status' => $status,
            'serviceType' => $serviceType->value,
            'serviceLabel' => $this->serviceLabel(),
            'paymentMethod' => $paymentMethod?->value,
            'paymentLabel' => $this->paymentLabel($paymentMethod),
            // A bill paid in parts: [{method, label, amount}], biggest first.
            'paymentSplit' => $this->payment_split ? array_map(fn ($p) => [
                'method' => $p['method'],
                'label' => PaymentMethod::tryFrom((string) $p['method'])?->label() ?? $p['method'],
                'amount' => (float) $p['amount'],
            ], $this->payment_split) : null,
            // The table with this bill's letter (T5-A) — what KOTs, bills and cards show.
            'tableLabel' => $this->tableName(),
            // The table alone (T5), to match it against the shop's tables.
            'tableBase' => $this->diningTable?->label,
            'tableBill' => $this->table_bill,
            'serviceAddress' => $this->service_address,
            'deliveryPhone' => $this->delivery_phone,
            // A number to send the bill to on WhatsApp: the customer's account or the counter mobile.
            'hasMobile' => $this->customer_id !== null || filled($this->delivery_phone),
            // The latest bill on WhatsApp: sent → delivered → read, or failed with why.
            'whatsapp' => $this->when($this->relationLoaded('latestWhatsApp'), fn () => $this->latestWhatsApp ? [
                'kind' => $this->latestWhatsApp->purpose === 'order_payment' ? 'payment' : 'receipt',
                'status' => $this->latestWhatsApp->status,
                'error' => $this->latestWhatsApp->status === 'failed' ? $this->latestWhatsApp->error : null,
                'at' => $this->latestWhatsApp->updated_at?->toIso8601String(),
            ] : null),
            'deliveryLocation' => $this->delivery_lat !== null && $this->delivery_lng !== null
                ? ['lat' => (float) $this->delivery_lat, 'lng' => (float) $this->delivery_lng]
                : null,
            'subtotal' => (float) $this->subtotal,
            'coinsUsed' => (int) $this->coins_used,
            'coinDiscount' => (float) $this->coin_discount,
            // The shop's automatic bill discount and the coupon applied.
            'billDiscount' => (float) $this->bill_discount,
            'couponDiscount' => (float) $this->coupon_discount,
            'couponCode' => $this->coupon_id ? $this->coupon()->withTrashed()->value('code') : null,
            'deliveryFee' => (float) $this->delivery_fee,
            // Discount given at the counter.
            'manualDiscount' => (float) $this->manual_discount,
            'manualDiscountPercent' => $this->manual_discount_percent !== null ? (float) $this->manual_discount_percent : null,
            'discountReason' => $this->discount_reason,
            // The bill's GST part (null = no GST / service charge on this order).
            'tax' => $this->tax_mode !== null ? [
                'mode' => $this->tax_mode,
                'taxable' => (float) $this->taxable_amount,
                'cgst' => (float) $this->cgst,
                'sgst' => (float) $this->sgst,
                'total' => round((float) $this->cgst + (float) $this->sgst, 2),
                'serviceCharge' => (float) $this->service_charge,
                'serviceChargePercent' => (float) $this->service_charge_percent,
                'roundOff' => (float) $this->round_off,
                // Rate => [taxable, tax], for the GST summary on the bill.
                'rates' => $this->whenLoaded('items', fn () => $this->items
                    ->filter(fn ($i) => $i->tax_rate !== null)
                    ->groupBy(fn ($i) => rtrim(rtrim(number_format((float) $i->tax_rate, 2, '.', ''), '0'), '.'))
                    ->map(fn ($g, $rate) => [
                        'rate' => (float) $rate,
                        'taxable' => round((float) $g->sum('taxable_value'), 2),
                        'tax' => round((float) $g->sum('tax_amount'), 2),
                    ])->values()->all()),
            ] : null,
            'invoiceNo' => $this->invoice_no,
            // Who issued the bill, for a proper tax invoice on the customer's
            // side. Only on a single order (the list skips the extra queries).
            'seller' => $this->when(
                $this->tax_mode !== null && $this->relationLoaded('business') && $this->business?->relationLoaded('posSetting'),
                fn () => $this->seller(),
            ),
            // Listee's fee and what the shop keeps — for the shop's eyes only.
            $this->mergeWhen($request->routeIs('business.*'), fn () => [
                'platformFee' => (float) $this->platform_fee,
                'gatewayFee' => (float) $this->gateway_fee,
                'vendorEarning' => $this->vendor_earning !== null ? (float) $this->vendor_earning : null,
            ]),
            'total' => (float) $this->total,
            // How the bill splits. `paymentChoice` is null on orders from before
            // online payment existed, which were all cash at the counter.
            'paymentChoice' => $this->payment_choice,
            'onlineAmount' => (float) $this->online_amount,
            'convenienceFee' => (float) $this->convenience_fee,
            'paidOnline' => $this->isPaidOnline(),
            // Paying the shop's own UPI: waiting (the shop checks its bank),
            // received or missing; what was asked for and what came so far.
            'upiState' => $this->upi_state,
            'upiAmount' => (float) $this->upi_amount,
            'upiPaid' => (float) $this->upi_paid,
            'upiAskedAt' => $this->upi_asked_at?->toIso8601String(),
            // Customer side: this bill can be paid by UPI now.
            'canPayUpi' => $this->when(
                ! $request->routeIs('business.*') && $this->relationLoaded('business'),
                fn () => in_array($this->status, [OrderStatus::Placed, OrderStatus::Confirmed], true) && $this->amountDue() > 0 && $this->business !== null
                    && app(UpiPaymentService::class)->available($this->business),
            ),
            // What the shop still collects in person. The convenience fee is never
            // in it: that paid for the gateway, not the order.
            'amountDue' => $this->amountDue(),
            'coinsEarned' => (int) $this->coins_earned,
            'note' => $this->note,
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'itemCount' => $this->whenLoaded('items', fn () => $this->items->sum('quantity')),
            'businessName' => $this->whenLoaded('business', fn () => $this->business?->name),
            'businessSlug' => $this->whenLoaded('business', fn () => $this->business?->slug),
            // Whether the customer has already reviewed this shop — drives the
            // post-order review nudge. Attached by the customer OrderController.
            'reviewed' => (bool) $this->resource->getAttribute('already_reviewed'),
            // A walk-in order has no account: the name said at the counter.
            'customerName' => $this->customer_label ?? $this->whenLoaded('customer', fn () => $this->customer?->name),
            // 'app' = the customer ordered; 'counter' = the shop took it in person.
            'source' => $this->source ?? 'app',
            'kitchenStatus' => $this->kitchen_status?->value,
            'readyAt' => $this->ready_at?->toIso8601String(),
            // The timer: minutes promised on accepting, and the time it runs to.
            'prepMinutes' => $this->prep_minutes,
            'readyBy' => $this->ready_by?->toIso8601String(),
            // The later pickup time the customer asked for (null = soon as possible).
            'pickupAt' => $this->pickup_at?->toIso8601String(),
            // Whether the customer sees the live countdown (the shop's setting).
            'showCountdown' => $this->when(
                $this->relationLoaded('business') && in_array($this->status, [OrderStatus::Placed, OrderStatus::Confirmed, OrderStatus::Paid], true),
                fn () => (bool) ($this->business?->serviceSetting?->show_countdown ?? true),
            ),
            // Added (+) or taken off (-) since the kitchen last marked it ready.
            'kitchenChanges' => array_values($this->kitchen_changes ?? []),
            'kitchenUpdatedAt' => $this->kitchen_updated_at?->toIso8601String(),
            'billPrintedAt' => $this->bill_printed_at?->toIso8601String(),
            // KOTs sent for this bill, and food taken off after the kitchen had
            // it: shown struck out, never in the total.
            'kotCount' => (int) ($this->kot_count ?? 1),
            // The shop's own word for this party at the table ("Seat 2").
            'tableTag' => $this->table_tag,
            // Other tables this party sits at, joined to this bill.
            'joinedTables' => $this->joinedTableLabels(),
            'cancelledItems' => array_values($this->cancelled_items ?? []),
            'placedAt' => $this->placed_at?->toIso8601String(),
            'confirmedAt' => $this->confirmed_at?->toIso8601String(),
            'paidAt' => $this->paid_at?->toIso8601String(),
            'completedAt' => $this->completed_at?->toIso8601String(),
            // Who did what (the shop's eyes only).
            $this->mergeWhen($request->routeIs('business.*'), fn () => [
                // The number to call about this order: the one given with it, else the customer's account.
                'customerPhone' => CustomerOfferResource::whole($this->delivery_phone)
                    ?? CustomerOfferResource::whole($this->whenLoaded('customer', fn () => $this->customer?->phone, null)),
                'createdBy' => $this->created_by ? $this->creator?->name : null,
                // counter · waiter · table_qr · app: the tag on the shop's card.
                'channel' => $this->resource->channel(),
                'cancelledAt' => $this->cancelled_at?->toIso8601String(),
                'cancelReason' => $this->cancel_reason,
                'mergedInto' => $this->merged_into_id ? Order::whereKey($this->merged_into_id)->value('token') : null,
            ]),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }

    /** "Cash", or "Cash ₹300 + UPI ₹200" for a bill paid in parts. */
    private function paymentLabel(?PaymentMethod $method): ?string
    {
        if (! $this->payment_split) {
            return $method?->label();
        }

        return collect($this->payment_split)->map(function ($p) {
            $amount = rtrim(rtrim(number_format((float) $p['amount'], 2, '.', ''), '0'), '.');

            return (PaymentMethod::tryFrom((string) $p['method'])?->label() ?? $p['method']).' ₹'.$amount;
        })->join(' + ');
    }

    /** @return array<string, mixed> */
    private function seller(): array
    {
        $business = $this->business;
        $pos = $business->posSetting;
        $gstin = $business->gst ? strtoupper((string) $business->gst) : null;
        $taxed = ((float) $this->cgst + (float) $this->sgst) > 0;

        return [
            'name' => $business->name,
            'legalName' => $pos?->legal_name ?: $business->name,
            'gstin' => $gstin,
            'fssai' => $pos?->fssai,
            'address' => trim(implode(', ', array_filter([$business->address, $business->city]))) ?: null,
            'phone' => $business->phone,
            // "08 - Rajasthan": intra-state supply, so CGST + SGST.
            'placeOfSupply' => $gstin ? TaxService::stateLabel(substr($gstin, 0, 2)) : null,
            // Restaurant service.
            'sac' => '996331',
            'footer' => $pos?->bill_footer,
            // A "Tax invoice" needs GST charged and a GSTIN; otherwise it is a bill.
            'isTaxInvoice' => $taxed && $gstin !== null,
        ];
    }
}
