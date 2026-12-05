<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\JescoOrderStatusSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

test('Jesco status sync completes Express orders when Jesco reports successful', function () {
    config([
        'services.jesco.base_url' => 'https://jesco.test/api/v1',
        'services.jesco.api_key' => 'test-api-key',
    ]);

    $user = User::factory()->create();
    $product = Product::create([
        'name' => 'MTN Express',
        'network' => 'MTN',
        'product_type' => 'customer_product',
        'expiry' => 'non expiry',
    ]);
    $order = Order::create([
        'user_id' => $user->id,
        'total' => 10,
        'network' => 'MTN',
        'reference_id' => '12345',
        'order_pusher_status' => 'success',
        'beneficiary_number' => '0241234567',
    ]);
    $order->products()->attach($product->id, [
        'quantity' => 1,
        'price' => 10,
        'beneficiary_number' => '0241234567',
    ]);

    Http::fake([
        '*' => Http::response([
            'success' => true,
            'data' => ['status' => 'successful'],
        ]),
    ]);

    (new JescoOrderStatusSyncService())->syncOrderStatuses();

    Http::assertSent(fn (Request $request) => $request->url() === 'https://jesco.test/api/v1/purchases/12345'
        && $request->hasHeader('Authorization', 'Bearer test-api-key'));
    expect($order->fresh()->status)->toBe('completed');
});
