<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Order;
use App\Services\UpiPaymentService;
use App\Support\ApiResponse;
use App\Support\BillPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * The page behind the "Pay now" button in the payment message
 * (listee.org/pay/{order}): the shop, the bill and the shop's UPI. Anyone with
 * the link sees it, like a printed bill; the order id is a long random uuid and
 * nothing about the customer is shown.
 */
class BillPayController extends Controller
{
    /** GET /pay/{uuid} */
    public function show(string $uuid): JsonResponse
    {
        $bill = $this->bill($uuid);

        return $bill === null
            ? ApiResponse::error('Bill not found.', status: 404)
            : ApiResponse::success($bill, ($bill['demo'] ?? false) ? 'Test bill.' : 'Bill.');
    }

    /**
     * POST /pay/{uuid} { when: now | later } — the customer opens their UPI app
     * (the shop is asked to check its bank), or pays later after all. It never
     * marks anything paid: only the shop does.
     */
    public function pay(Request $request, string $uuid, UpiPaymentService $upi): JsonResponse
    {
        $data = $request->validate(['when' => ['required', Rule::in(['now', 'later'])]]);
        $order = Order::where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Bill not found.', status: 404);
        }
        $data['when'] === 'now' ? $upi->ask($order) : $upi->later($order);

        return ApiResponse::success($this->bill($uuid), 'Saved.');
    }

    /**
     * GET /pay/{uuid}/bill — the same bill as a PDF, attached to the WhatsApp
     * bill message (Meta downloads it from here when it sends the message).
     */
    public function pdf(string $uuid): Response
    {
        $bill = $this->bill($uuid);
        if ($bill === null) {
            return response('Bill not found.', 404, ['Content-Type' => 'text/plain']);
        }

        $rs = fn (float $n) => 'Rs.'.rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
        $pdf = (new BillPdf)->title($bill['shop']['name']);
        if (filled($bill['shop']['address'] ?? null)) {
            $pdf->text((string) $bill['shop']['address'], 'small');
        }
        if (filled($bill['shop']['phone'] ?? null)) {
            $pdf->text('Phone '.$bill['shop']['phone'], 'small');
        }
        $pdf->gap()
            ->row('Bill #'.$bill['token'], $bill['placedAt'] ? now()->parse($bill['placedAt'])->timezone('Asia/Kolkata')->format('d M Y, h:i A') : '', true)
            ->rule();
        foreach ($bill['items'] as $item) {
            $pdf->row($item['quantity'].' x '.$item['name'], $rs((float) $item['total']));
        }
        $pdf->rule()->row('Total', $rs((float) $bill['total']), true);
        if ($bill['state'] === 'due') {
            if ($bill['amountDue'] < $bill['total']) {
                $pdf->row('Paid', $rs((float) $bill['total'] - (float) $bill['amountDue']));
            }
            $pdf->row('To pay', $rs((float) $bill['amountDue']), true);
            if ($bill['upi'] !== null) {
                $pdf->gap()->text('Pay by UPI to '.$bill['upi']['id'].' ('.$bill['upi']['name'].')');
            }
        } elseif ($bill['state'] === 'paid') {
            $pdf->gap()->text('PAID - thank you!', 'bold');
        } else {
            $pdf->gap()->text('This order was cancelled.', 'bold');
        }
        if ($bill['demo'] ?? false) {
            $pdf->text('TEST BILL - sent by the shop to try WhatsApp bills.', 'bold');
        }
        $pdf->gap()->text('See this bill online: '.rtrim((string) config('app.frontend_url', 'https://listee.org'), '/').'/pay/'.$uuid, 'small')
            ->text('Bill sent by Listee for the shop.', 'small');

        $name = 'Bill-'.preg_replace('/[^A-Za-z0-9-]+/', '', (string) $bill['token']).'.pdf';

        return response($pdf->render(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** @return array<string, mixed>|null */
    private function bill(string $uuid): ?array
    {
        // The shop's own test message: a ₹1 sample bill with the shop's real UPI.
        if (str_starts_with($uuid, 'demo-')) {
            return $this->demo(substr($uuid, 5));
        }

        $order = Order::query()
            ->where('uuid', $uuid)
            ->with(['business', 'business.posSetting', 'items'])
            ->first();
        if ($order === null || $order->business === null) {
            return null;
        }

        $settings = $order->business->posSettings();
        $open = in_array($order->status, [OrderStatus::Placed, OrderStatus::Confirmed], true);

        return [
            'shop' => $this->shop($order->business),
            'token' => (string) $order->token,
            'placedAt' => $order->placed_at?->toIso8601String(),
            'total' => (float) $order->total,
            'amountDue' => $open ? $order->amountDue() : 0.0,
            // paid | cancelled | due
            'state' => $order->status === OrderStatus::Cancelled ? 'cancelled' : ($open && $order->amountDue() > 0 ? 'due' : 'paid'),
            'items' => $order->items->map(fn ($i) => [
                'name' => $i->name,
                'quantity' => (int) $i->quantity,
                'total' => round((float) $i->unit_price * (int) $i->quantity, 2),
            ])->values(),
            'upi' => filled($settings->upi_id) ? ['id' => $settings->upi_id, 'name' => $settings->upi_name ?: $order->business->name] : null,
            // The shop checks its bank and answers here: waiting | received | missing.
            'upiCheck' => app(UpiPaymentService::class)->available($order->business),
            'upiState' => $order->upi_state,
            'upiPaid' => (float) $order->upi_paid,
        ];
    }

    /** @return array<string, mixed>|null */
    private function demo(string $businessUuid): ?array
    {
        $business = Business::query()->where('uuid', $businessUuid)->with('posSetting')->first();
        if ($business === null) {
            return null;
        }
        $settings = $business->posSettings();
        $upi = filled($settings->upi_id);

        return [
            'shop' => $this->shop($business),
            'token' => 'TEST',
            'placedAt' => now()->toIso8601String(),
            'total' => 1.0,
            'amountDue' => $upi ? 1.0 : 0.0,
            'state' => $upi ? 'due' : 'paid',
            'demo' => true,
            'items' => [['name' => 'Test item', 'quantity' => 1, 'total' => 1.0]],
            'upi' => $upi ? ['id' => $settings->upi_id, 'name' => $settings->upi_name ?: $business->name] : null,
        ];
    }

    /** @return array<string, string|null> */
    private function shop(Business $business): array
    {
        return [
            'name' => $business->name,
            'slug' => $business->slug,
            'logo' => $business->logo_path ? Storage::disk('public')->url($business->logo_path) : null,
            'address' => collect([$business->address ?? null, $business->city ?? null])->filter()->implode(', ') ?: null,
            'phone' => $business->phone ?? null,
        ];
    }
}
