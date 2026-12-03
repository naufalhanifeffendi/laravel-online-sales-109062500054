<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ShippingService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderWorkflowApiTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role, string $email): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $email,
            'password' => 'password123',
            'role' => $role,
        ]);
    }

    private function makeProduct(int $stock = 8): Product
    {
        $category = Category::firstOrCreate(['slug' => 'elektronik'], ['name' => 'Elektronik']);

        return Product::create([
            'category_id' => $category->id,
            'sku' => 'SKU-'.uniqid(),
            'name' => 'Produk Uji',
            'slug' => 'produk-uji-'.uniqid(),
            'description' => 'Produk contoh',
            'price' => 100000,
            'stock' => $stock,
            'is_active' => true,
        ]);
    }

    private function makeShipping(): ShippingService
    {
        return ShippingService::create([
            'courier' => 'JNE',
            'service' => 'REG',
            'eta' => '2-3 hari',
            'cost' => 20000,
            'is_active' => true,
        ]);
    }

    private function makeOrder(User $customer, Product $product, string $status = 'pending', int $quantity = 2): Order
    {
        $order = Order::create([
            'code' => 'ORD-TEST-'.strtoupper(substr(uniqid(), -6)),
            'user_id' => $customer->id,
            'recipient_name' => 'Penerima',
            'phone' => '0812',
            'address' => 'Alamat uji',
            'shipping_courier' => 'JNE',
            'shipping_service' => 'REG',
            'shipping_eta' => '2-3 hari',
            'subtotal' => 100000 * $quantity,
            'shipping_cost' => 20000,
            'grand_total' => 100000 * $quantity + 20000,
            'status' => $status,
            'ordered_at' => now(),
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'price' => 100000,
            'quantity' => $quantity,
            'subtotal' => 100000 * $quantity,
        ]);

        return $order;
    }

    public function test_checkout_requires_token(): void
    {
        $this->postJson('/api/v1/checkout', [])->assertUnauthorized();
    }

    public function test_admin_cannot_use_customer_checkout(): void
    {
        $admin = $this->makeUser('admin', 'admin@example.com');
        Sanctum::actingAs($admin, ['admin']);

        $this->postJson('/api/v1/checkout', [])->assertForbidden();
    }

    public function test_checkout_rejects_quantity_above_stock(): void
    {
        $customer = $this->makeUser('customer', 'customer@example.com');
        Sanctum::actingAs($customer, ['customer']);
        $product = $this->makeProduct(3);
        $shipping = $this->makeShipping();

        $this->postJson('/api/v1/checkout', [
            'recipient_name' => 'Pelanggan',
            'phone' => '081234567890',
            'address' => 'Purwokerto',
            'shipping_service_id' => $shipping->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 5],
            ],
        ])->assertUnprocessable();

        $this->assertSame(3, $product->fresh()->stock);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_checkout_rejects_duplicate_products(): void
    {
        $customer = $this->makeUser('customer', 'customer@example.com');
        Sanctum::actingAs($customer, ['customer']);
        $product = $this->makeProduct();
        $shipping = $this->makeShipping();

        $this->postJson('/api/v1/checkout', [
            'recipient_name' => 'Pelanggan',
            'phone' => '081234567890',
            'address' => 'Purwokerto',
            'shipping_service_id' => $shipping->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])->assertUnprocessable();
    }

    public function test_customer_cannot_open_admin_orders(): void
    {
        $customer = $this->makeUser('customer', 'customer@example.com');
        Sanctum::actingAs($customer, ['customer']);

        $this->getJson('/api/v1/admin/orders')->assertForbidden();
    }

    public function test_customer_cannot_read_another_customers_order(): void
    {
        $owner = $this->makeUser('customer', 'pemilik@example.com');
        $other = $this->makeUser('customer', 'lain@example.com');
        $order = $this->makeOrder($owner, $this->makeProduct());

        Sanctum::actingAs($other, ['customer']);

        $this->getJson('/api/v1/orders/'.$order->id)->assertNotFound();
    }

    public function test_admin_can_confirm_pending_order(): void
    {
        $admin = $this->makeUser('admin', 'admin@example.com');
        $customer = $this->makeUser('customer', 'customer@example.com');
        $order = $this->makeOrder($customer, $this->makeProduct());

        Sanctum::actingAs($admin, ['admin']);

        $this->patchJson('/api/v1/admin/orders/'.$order->id.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'confirmed', 'validated_by' => $admin->id]);
    }

    public function test_admin_cannot_skip_order_status(): void
    {
        $admin = $this->makeUser('admin', 'admin@example.com');
        $customer = $this->makeUser('customer', 'customer@example.com');
        $order = $this->makeOrder($customer, $this->makeProduct());

        Sanctum::actingAs($admin, ['admin']);

        $this->patchJson('/api/v1/admin/orders/'.$order->id.'/status', ['status' => 'shipped'])
            ->assertStatus(409);
    }

    public function test_admin_cancel_restores_stock(): void
    {
        $admin = $this->makeUser('admin', 'admin@example.com');
        $customer = $this->makeUser('customer', 'customer@example.com');
        $product = $this->makeProduct(6);
        $order = $this->makeOrder($customer, $product, 'pending', 2);

        Sanctum::actingAs($admin, ['admin']);

        $this->patchJson('/api/v1/admin/orders/'.$order->id.'/cancel')->assertOk();

        $this->assertSame(8, $product->fresh()->stock);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'type' => 'IN',
            'reference' => 'CANCEL-'.$order->code,
        ]);
    }
}