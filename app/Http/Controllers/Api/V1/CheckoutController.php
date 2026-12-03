<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CheckoutApiRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShippingService;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;

class CheckoutController extends Controller
{
    public function store(CheckoutApiRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = $request->user();

        $order = DB::transaction(function () use ($data, $user) {
            $shipping = ShippingService::where('id', $data['shipping_service_id'])
                ->where('is_active', true)
                ->first();

            if (! $shipping) {
                throw ValidationException::withMessages([
                    'shipping_service_id' => ['Layanan ekspedisi tidak aktif atau tidak ditemukan.'],
                ]);
            }

            $requestedQty = [];
            foreach ($data['items'] as $row) {
                $requestedQty[(int) $row['product_id']] = (int) $row['quantity'];
            }

            $products = Product::whereIn('id', array_keys($requestedQty))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $subtotal = 0;
            $preparedItems = [];

            foreach ($requestedQty as $productId => $qty) {
                $product = $products->get($productId);

                if (! $product || ! $product->is_active) {
                    throw ValidationException::withMessages([
                        'items' => ["Produk ID {$productId} tidak aktif atau tidak tersedia."],
                    ]);
                }

                if ($product->stock < $qty) {
                    throw ValidationException::withMessages([
                        'items' => ["Stok produk {$product->name} tidak mencukupi (tersisa {$product->stock})."],
                    ]);
                }

                $lineSubtotal = (float) $product->price * $qty;
                $subtotal += $lineSubtotal;

                $preparedItems[] = [
                    'product' => $product,
                    'quantity' => $qty,
                    'price' => $product->price,
                    'subtotal' => $lineSubtotal,
                ];
            }

            $shippingCost = (float) $shipping->cost;
            $grandTotal = $subtotal + $shippingCost;

            do {
                $code = 'ORD-' . now()->format('Ymd') . '-' . strtoupper(Str::random(6));
            } while (Order::where('code', $code)->exists());

            $order = Order::create([
                'code' => $code,
                'user_id' => $user->id,
                'shipping_service_id' => $shipping->id,
                'recipient_name' => $data['recipient_name'],
                'phone' => $data['phone'],
                'address' => $data['address'],
                'shipping_courier' => $shipping->courier,
                'shipping_service' => $shipping->service,
                'shipping_eta' => $shipping->eta,
                'subtotal' => $subtotal,
                'shipping_cost' => $shippingCost,
                'grand_total' => $grandTotal,
                'status' => 'pending',
                'ordered_at' => now(),
            ]);

            foreach ($preparedItems as $item) {
                $product = $item['product'];

                $order->items()->create([
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'price' => $item['price'],
                    'quantity' => $item['quantity'],
                    'subtotal' => $item['subtotal'],
                ]);

                $product->decrement('stock', $item['quantity']);

                StockMovement::create([
                    'product_id' => $product->id,
                    'user_id' => $user->id,
                    'type' => 'OUT',
                    'quantity' => $item['quantity'],
                    'reference' => $order->code,
                    'notes' => 'Checkout API ' . $order->code,
                    'movement_at' => now(),
                ]);
            }

            return $order->load(['items', 'user']);
        });

        return (new OrderResource($order))
            ->response()
            ->setStatusCode(201);
    }
}