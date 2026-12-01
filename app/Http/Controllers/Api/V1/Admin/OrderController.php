<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = Order::query()
            ->with(['user', 'items'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('q'), function ($query) use ($request) {
                $keyword = $request->string('q')->toString();
                $query->where(function ($sub) use ($keyword) {
                    $sub->where('code', 'like', "%{$keyword}%")
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$keyword}%"));
                });
            })
            ->latest('ordered_at')
            ->paginate(15)
            ->withQueryString();

        return OrderResource::collection($orders);
    }

    public function show(Order $order): OrderResource
    {
        return new OrderResource($order->load(['user', 'items']));
    }

    public function confirm(Request $request, Order $order): OrderResource|JsonResponse
    {
        if ($order->status !== 'pending') {
            return response()->json([
                'message' => 'Hanya pesanan berstatus pending yang dapat dikonfirmasi.',
            ], 409);
        }

        $order->update([
            'status' => 'confirmed',
            'validated_by' => $request->user()->id,
            'validated_at' => now(),
        ]);

        return new OrderResource($order->fresh()->load(['user', 'items']));
    }

    public function updateStatus(Request $request, Order $order): OrderResource|JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:processed,shipped,completed'],
        ]);

        $allowedNext = [
            'confirmed' => 'processed',
            'processed' => 'shipped',
            'shipped' => 'completed',
        ];

        $expectedNext = $allowedNext[$order->status] ?? null;

        if ($expectedNext !== $validated['status']) {
            return response()->json([
                'message' => "Transisi status dari {$order->status} ke {$validated['status']} tidak diizinkan.",
            ], 409);
        }

        $order->update([
            'status' => $validated['status'],
        ]);

        return new OrderResource($order->fresh()->load(['user', 'items']));
    }

    public function cancel(Request $request, Order $order): OrderResource|JsonResponse
    {
        if (! in_array($order->status, ['pending', 'confirmed'], true)) {
            return response()->json([
                'message' => 'Pesanan hanya dapat dibatalkan saat berstatus pending atau confirmed.',
            ], 409);
        }

        DB::transaction(function () use ($request, $order) {
            $order->load('items');

            foreach ($order->items as $item) {
                if ($item->product_id) {
                    $product = Product::where('id', $item->product_id)->lockForUpdate()->first();
                    if ($product) {
                        $product->increment('stock', $item->quantity);

                        StockMovement::create([
                            'product_id' => $product->id,
                            'user_id' => $request->user()->id,
                            'type' => 'IN',
                            'quantity' => $item->quantity,
                            'reference' => 'CANCEL-' . $order->code,
                            'notes' => 'Pembatalan pesanan ' . $order->code,
                            'movement_at' => now(),
                        ]);
                    }
                }
            }

            $order->update([
                'status' => 'cancelled',
            ]);
        });

        return new OrderResource($order->fresh()->load(['user', 'items']));
    }
}