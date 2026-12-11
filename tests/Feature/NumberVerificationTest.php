<?php

use App\Models\Setting;
use App\Models\Order;
use App\Models\User;
use App\Models\VerifiedNumber;

test('dashboard can check MTN Express number verification', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Setting::set('number_restriction_enabled', 1);

    VerifiedNumber::create(['phone_number' => '0241234567']);
    Order::create([
        'user_id' => $user->id,
        'total' => 10,
        'beneficiary_number' => '0551234567',
        'network' => 'MTN',
    ]);

    $this->postJson(route('dashboard.verify-number'), [
        'beneficiary_number' => '0241234567',
        'network' => 'MTN_EXPRESS',
    ])
        ->assertOk()
        ->assertJsonPath('allowed', true)
        ->assertJsonPath('checks.verified_number', true);

    $this->postJson(route('dashboard.verify-number'), [
        'beneficiary_number' => '0551234567',
        'network' => 'MTN_EXPRESS',
    ])
        ->assertOk()
        ->assertJsonPath('allowed', true)
        ->assertJsonPath('checks.verified_number', true);

    $this->postJson(route('dashboard.verify-number'), [
        'beneficiary_number' => '0501234567',
        'network' => 'MTN_EXPRESS',
    ])
        ->assertOk()
        ->assertJsonPath('allowed', false)
        ->assertJsonPath('checks.verified_number', false);
});
