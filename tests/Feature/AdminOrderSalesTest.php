<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('cancelling an order created today removes its total from admin daily sales', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $customer = User::factory()->create(['wallet_balance' => 0]);

    $cancelledOrder = Order::create([
        'user_id' => $customer->id,
        'total' => 12.50,
        'beneficiary_number' => '1234567890',
        'network' => 'mtn',
    ]);

    Order::create([
        'user_id' => $customer->id,
        'total' => 25.00,
        'beneficiary_number' => '1234567891',
        'network' => 'mtn',
    ]);

    $this->actingAs($admin)
        ->from(route('admin.orders'))
        ->put(route('admin.orders.updateStatus', $cancelledOrder), ['status' => 'cancelled'])
        ->assertRedirect(route('admin.orders'));

    $this->get(route('admin.orders'), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.dailyTotalSales', fn ($value) => (float) $value === 25.0);
});
