<?php

use App\Models\Commission;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\CommissionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

uses(Tests\TestCase::class);

beforeEach(function () {
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->string('role')->default('customer');
        $table->timestamp('email_verified_at')->nullable();
        $table->timestamps();
    });

    Schema::create('commissions', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('agent_id');
        $table->decimal('commission_amount', 10, 2);
        $table->unsignedInteger('quantity');
        $table->enum('status', ['pending', 'available', 'withdrawn']);
        $table->decimal('withdrawn_amount', 10, 2)->default(0);
        $table->timestamp('available_at')->nullable();
        $table->timestamps();
    });

    Schema::create('referral_commissions', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('referrer_id');
        $table->decimal('referral_amount', 10, 2);
        $table->enum('status', ['pending', 'available', 'withdrawn']);
        $table->decimal('withdrawn_amount', 10, 2)->default(0);
        $table->timestamp('available_at')->nullable();
        $table->timestamps();
    });

    Schema::create('withdrawals', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('agent_id');
        $table->decimal('amount', 10, 2);
        $table->decimal('net_amount', 10, 2)->nullable();
        $table->string('status');
        $table->string('withdrawal_type')->nullable();
        $table->text('notes')->nullable();
        $table->timestamp('processed_at')->nullable();
        $table->timestamps();
    });

    User::create([
        'name' => 'Commission agent',
        'email' => 'agent@example.test',
        'password' => 'password',
        'role' => 'agent',
        'email_verified_at' => now(),
    ]);
});

afterEach(function () {
    Schema::dropIfExists('withdrawals');
    Schema::dropIfExists('referral_commissions');
    Schema::dropIfExists('commissions');
    Schema::dropIfExists('users');
});

test('withdrawal debit rejects overdraw without partially changing commissions', function () {
    $commission = Commission::create([
        'agent_id' => 1,
        'commission_amount' => 100,
        'quantity' => 1,
        'status' => 'available',
        'withdrawn_amount' => 0,
    ]);

    $service = app(CommissionService::class);
    $service->processWithdrawal(1, 75);

    expect(fn () => $service->processWithdrawal(1, 75))
        ->toThrow(ValidationException::class);

    expect((float) $commission->fresh()->withdrawn_amount)->toBe(75.0)
        ->and($commission->fresh()->status)->toBe('available');
});

test('pending withdrawals are reserved from the agent available balance', function () {
    Commission::create([
        'agent_id' => 1,
        'commission_amount' => 100,
        'quantity' => 1,
        'status' => 'available',
        'withdrawn_amount' => 0,
    ]);
    Withdrawal::create([
        'agent_id' => 1,
        'amount' => 80,
        'status' => 'pending',
    ]);

    expect(app(CommissionService::class)->getAgentStats(1)['available_balance'])->toBe(20.0);
});

test('admin approval cannot approve more than the commission balance', function () {
    $admin = User::create([
        'name' => 'Admin',
        'email' => 'admin@example.test',
        'password' => 'password',
        'role' => 'admin',
        'email_verified_at' => now(),
    ]);
    $agent = User::where('role', 'agent')->firstOrFail();
    Commission::create([
        'agent_id' => $agent->id,
        'commission_amount' => 100,
        'quantity' => 1,
        'status' => 'available',
        'withdrawn_amount' => 0,
    ]);
    $firstWithdrawal = Withdrawal::create([
        'agent_id' => $agent->id,
        'amount' => 75,
        'net_amount' => 73.50,
        'status' => 'pending',
        'withdrawal_type' => 'mobile_money',
    ]);
    $secondWithdrawal = Withdrawal::create([
        'agent_id' => $agent->id,
        'amount' => 75,
        'net_amount' => 73.50,
        'status' => 'pending',
        'withdrawal_type' => 'mobile_money',
    ]);

    $this->actingAs($admin)
        ->from(route('admin.withdrawals'))
        ->post(route('admin.withdrawals.process', $firstWithdrawal), ['action' => 'approve'])
        ->assertRedirect(route('admin.withdrawals'))
        ->assertSessionHas('success');

    $this->post(route('admin.withdrawals.process', $secondWithdrawal), ['action' => 'approve'])
        ->assertRedirect(route('admin.withdrawals'))
        ->assertSessionHas('error', 'Insufficient commission balance for this withdrawal. The request remains pending.');

    expect($firstWithdrawal->fresh()->status)->toBe('approved')
        ->and($secondWithdrawal->fresh()->status)->toBe('pending')
        ->and((float) $agent->commissions()->sum('withdrawn_amount'))->toBe(75.0);
});
