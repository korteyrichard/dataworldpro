<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Order;
use App\Models\Commission;
use App\Models\Transaction;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use App\Services\MoolreSmsService;

class AdminDashboardController extends Controller
{
    /**
     * Display the admin dashboard.
     */
    public function index()
    {
        $today = now()->today();
        
        // Use count queries instead of fetching all data
        $stats = [
            'totalUsers' => User::count(),
            'totalProducts' => Product::count(),
            'totalOrders' => Order::count(),
            'totalTransactions' => Transaction::count(),
            'todayUsers' => User::whereDate('created_at', $today)->count(),
            'todayOrders' => Order::whereDate('created_at', $today)->count(),
            'todayTransactions' => Transaction::whereDate('created_at', $today)->count(),
        ];

        return Inertia::render('Admin/Dashboard', [
            'stats' => $stats,
            'jaybartOrderPusherEnabled' => (bool) Setting::get('jaybart_order_pusher_enabled', 1),
            'codecraftOrderPusherEnabled' => (bool) Setting::get('codecraft_order_pusher_enabled', 1),
            'jescoOrderPusherEnabled' => (bool) Setting::get('jesco_order_pusher_enabled', 1),
            'easydataOrderPusherEnabled' => (bool) Setting::get('easydata_order_pusher_enabled', 1),
            'skanka5OrderPusherEnabled' => (bool) Setting::get('skanka5_order_pusher_enabled', 1),
            'skanka5TelecelOrderPusherEnabled' => (bool) Setting::get('skanka5_telecel_order_pusher_enabled', 1),
            'codecraftMtnOrderPusherEnabled' => (bool) Setting::get('codecraft_mtn_order_pusher_enabled', 1),
            'dataflowOrderPusherEnabled' => (bool) Setting::get('dataflow_order_pusher_enabled', 0),
            'masterNetOrderPusherEnabled' => (bool) Setting::get('successbizhub_order_pusher_enabled', 0),
            'masterNetGhOrderPusherEnabled' => (bool) Setting::get('masternetgh_order_pusher_enabled', 0),
            'bundlePortalMtnApiEnabled'      => (bool) Setting::get('bundleportal_mtn_api_enabled', 0),
            'bundlePortalMtn2ApiEnabled'     => (bool) Setting::get('bundleportal_mtn_2_api_enabled', 0),
            'bundlePortalMtn3ApiEnabled'     => (bool) Setting::get('bundleportal_mtn_3_api_enabled', 0),
            'bundlePortalMtnExpressApiEnabled' => (bool) Setting::get('bundleportal_mtn_express_api_enabled', 0),
            'bundlePortalMtnExpress2ApiEnabled' => (bool) Setting::get('bundleportal_mtn_express_2_api_enabled', 0),
            'bundlePortalMtnExpress3ApiEnabled' => (bool) Setting::get('bundleportal_mtn_express_3_api_enabled', 0),
            'jescoMtnExpressOrderPusherEnabled' => (bool) Setting::get('jesco_mtn_express_order_pusher_enabled', 0),
            'skanka5MtnExpressOrderPusherEnabled' => (bool) Setting::get('skanka5_mtn_express_order_pusher_enabled', 0),
            'masterNetGhMtnExpressOrderPusherEnabled' => (bool) Setting::get('masternetgh_mtn_express_order_pusher_enabled', 0),
            'dataflowMtnExpressOrderPusherEnabled' => (bool) Setting::get('dataflow_mtn_express_order_pusher_enabled', 0),
            'bundlePortalApiEnabled'         => (bool) Setting::get('bundleportal_api_enabled', 0),
        ]);
    }

    /**
     * Display the admin users page.
     */
    public function users(Request $request)
    {
        $users = User::query();

        // Search by email
        if ($request->has('email') && $request->input('email') !== '') {
            $users->where('email', 'like', '%' . $request->input('email') . '%');
        }

        // Filter by role
        if ($request->has('role') && $request->input('role') !== '') {
            $users->where('role', $request->input('role'));
        }

        // Get user statistics
        $totalUsers = User::count();
        $customerCount = User::where('role', 'customer')->count();
        $agentCount = User::where('role', 'agent')->count();
        $adminCount = User::where('role', 'admin')->count();
        $dealerCount = User::where('role', 'dealer')->count();
        $totalWalletBalance = User::sum('wallet_balance');

        return Inertia::render('Admin/Users', [
            'users' => $users->select('id', 'name', 'email', 'role', 'wallet_balance', 'created_at', 'updated_at')->paginate(15)->appends($request->query()),
            'filterEmail' => $request->input('email', ''),
            'filterRole' => $request->input('role', ''),
            'userStats' => [
                'total' => $totalUsers,
                'customers' => $customerCount,
                'agents' => $agentCount,
                'admins' => $adminCount,
                'dealers' => $dealerCount,
                'totalWalletBalance' => $totalWalletBalance,
            ],
        ]);
    }

    /**
     * Display the admin products page.
     */
    public function products(Request $request)
    {
        $products = Product::with('variants');

        if ($request->has('network') && $request->input('network') !== '') {
            $products->where('network', 'like', '%' . $request->input('network') . '%');
        }

        $productsData = $products->get()->map(function ($product) {
            return [
                'id' => $product->id,
                'name' => $product->name,
                'description' => $product->description,
                'network' => $product->network,
                'product_type' => $product->product_type,
                'expiry' => $product->expiry,
                'has_variants' => $product->has_variants,
                'variants' => $product->variants,
                'price_range' => $product->getPriceRange(),
            ];
        });

        return Inertia::render('Admin/Products', [
            'products' => $productsData,
            'filterNetwork' => $request->input('network', ''),
        ]);
    }

    /**
     * Display the admin orders page.
     */
    public function orders(Request $request)
    {
        $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $orders = Order::with(['products' => function($query) {
            $query->withPivot('quantity', 'price', 'beneficiary_number', 'product_variant_id');
        }, 'user', 'commissions'])->select('*')->latest();

        $network = $request->input('network');
        if (is_string($network) && $network !== '') {
            if (strtoupper($network) === 'MTN_EXPRESS') {
                $orders->whereRaw('LOWER(TRIM(network)) = ?', ['mtn'])
                    ->whereHas('products', function ($query) {
                        $query->whereRaw('LOWER(TRIM(products.name)) = ?', ['mtn express']);
                    });
            } else {
                $orders->where('network', 'like', '%' . $network . '%');
            }
        }

        if ($request->has('status') && $request->input('status') !== '') {
            $orders->where('status', $request->input('status'));
        }

        if ($request->has('order_id') && $request->input('order_id') !== '') {
            $orders->where('id', $request->input('order_id'));
        }

        if ($request->has('beneficiary_number') && $request->input('beneficiary_number') !== '') {
            $orders->where('beneficiary_number', 'like', '%' . $request->input('beneficiary_number') . '%');
        }

        if ($request->has('order_pusher_status') && $request->input('order_pusher_status') !== '') {
            if ($request->input('order_pusher_status') === 'disabled') {
                $orders->where(function ($query) {
                    $query->where('order_pusher_status', 'disabled')
                        ->orWhereNull('order_pusher_status');
                });
            } else {
                $orders->where('order_pusher_status', $request->input('order_pusher_status'));
            }
        }

        if ($request->filled('date_from')) {
            $orders->whereDate('created_at', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $orders->whereDate('created_at', '<=', $request->input('date_to'));
        }

        if ($request->has('order_source') && $request->input('order_source') !== '') {
            $orders->where('order_source', $request->input('order_source'));
        }

        if ($request->has('email') && $request->input('email') !== '') {
            $orders->whereHas('user', function($query) use ($request) {
                $query->where('email', 'like', '%' . $request->input('email') . '%');
            });
        }

        $paginatedOrders = $orders->paginate(50)->appends($request->query());
        
        // Transform orders to include variant information and order source
        $paginatedOrders->getCollection()->transform(function($order) {
            $order->products = $order->products->map(function($product) {
                if ($product->pivot->product_variant_id) {
                    $variant = \App\Models\ProductVariant::find($product->pivot->product_variant_id);
                    if ($variant && isset($variant->variant_attributes['size'])) {
                        $product->size = strtoupper($variant->variant_attributes['size']);
                    }
                }
                return $product;
            });
            
            return $order;
        });

        $dailyTotalSales = Order::whereDate('created_at', today())
            ->where('status', '!=', 'cancelled')
            ->sum('total');

        return Inertia::render('Admin/Orders', [
            'orders' => $paginatedOrders,
            'filterNetwork' => $request->input('network', ''),
            'filterStatus' => $request->input('status', ''),
            'filterOrderPusherStatus' => $request->input('order_pusher_status', ''),
            'filterDateFrom' => $request->input('date_from', ''),
            'filterDateTo' => $request->input('date_to', ''),
            'searchOrderId' => $request->input('order_id', ''),
            'searchBeneficiaryNumber' => $request->input('beneficiary_number', ''),
            'filterOrderSource' => $request->input('order_source', ''),
            'searchEmail' => $request->input('email', ''),
            'dailyTotalSales' => $dailyTotalSales,
        ]);
    }

    /**
     * Delete an order.
     */
    public function deleteOrder(Order $order)
    {
        $order->delete();
        return redirect()->back()->with('success', 'Order deleted successfully.');
    }

    /**
     * Update an order's status.
     */
    public function updateOrderStatus(Request $request, Order $order)
    {
        $request->validate([
            'status' => 'required|string|in:pending,processing,completed,cancelled',
        ]);

        $oldStatus = $order->status;
        $order->update(['status' => $request->status]);

        // Handle automatic refund when order is cancelled
        if ($request->status === 'cancelled' && $oldStatus !== 'cancelled') {
            $user = $order->user;
            $refundAmount = $order->total;

            if ($this->isShopOrder($order)) {
                $this->creditShopCancellationToCommissions($order, (float) $refundAmount);
            } else {
                $balanceBefore = $user->wallet_balance;
                $user->increment('wallet_balance', $refundAmount);

                Transaction::create([
                    'user_id' => $user->id,
                    'order_id' => $order->id,
                    'amount' => $refundAmount,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceBefore + $refundAmount,
                    'status' => 'completed',
                    'type' => 'refund',
                    'description' => "Refund for cancelled order #{$order->id}",
                ]);
            }
            
            // Send SMS notification for refund
            if ($user->phone) {
                $smsService = new MoolreSmsService();
                $destination = $this->isShopOrder($order) ? 'your commissions' : 'your wallet';
                $message = "Your order #{$order->id} has been cancelled and GHS " . number_format($refundAmount, 2) . " has been credited to {$destination}.";
                $smsService->sendSms($user->phone, $message);
            }
        }

        // Send SMS if status changed to completed
        if ($request->status === 'completed' && $oldStatus !== 'completed' && $order->user->phone) {
            $smsService = new MoolreSmsService();
            $firstProduct = $order->products->first();
            $dataSize = '';
            if ($firstProduct->pivot->product_variant_id) {
                $variant = \App\Models\ProductVariant::find($firstProduct->pivot->product_variant_id);
                if ($variant && isset($variant->variant_attributes['size'])) {
                    $dataSize = strtoupper($variant->variant_attributes['size']) . ' ';
                }
            }
            $message = "Your order #{$order->id} for {$dataSize}{$firstProduct->name} to {$order->beneficiary_number} ({$order->network}) has been completed. Total: GHS " . number_format($order->total, 2);
            $smsService->sendSms($order->user->phone, $message);
        }

        return redirect()->back()->with('success', 'Order status updated successfully.');
    }

    /**
     * Bulk update order statuses.
     */
    public function bulkUpdateOrderStatus(Request $request)
    {
        $request->validate([
            'order_ids' => 'required|array|min:1',
            'order_ids.*' => 'exists:orders,id',
            'status' => 'required|string|in:pending,processing,completed,cancelled',
        ]);

        // Get orders before update for SMS notifications
        $orders = Order::with('user')->whereIn('id', $request->order_ids)->get();
        
        $updatedCount = Order::whereIn('id', $request->order_ids)
            ->update(['status' => $request->status]);

        // Handle automatic refunds when orders are cancelled
        if ($request->status === 'cancelled') {
            $smsService = new MoolreSmsService();
            foreach ($orders as $order) {
                if ($order->status !== 'cancelled') {
                    $user = $order->user;
                    $refundAmount = $order->total;

                    if ($this->isShopOrder($order)) {
                        // Bulk status updates bypass model observers.
                        app(\App\Services\CommissionService::class)->reverseCommissions($order);
                        $this->creditShopCancellationToCommissions($order, (float) $refundAmount);
                    } else {
                        $balanceBefore = $user->wallet_balance;
                        $user->increment('wallet_balance', $refundAmount);

                        Transaction::create([
                            'user_id' => $user->id,
                            'order_id' => $order->id,
                            'amount' => $refundAmount,
                            'balance_before' => $balanceBefore,
                            'balance_after' => $balanceBefore + $refundAmount,
                            'status' => 'completed',
                            'type' => 'refund',
                            'description' => "Refund for cancelled order #{$order->id}",
                        ]);
                    }
                    
                    // Send SMS notification for refund
                    if ($user->phone) {
                        $destination = $this->isShopOrder($order) ? 'your commissions' : 'your wallet';
                        $message = "Your order #{$order->id} has been cancelled and GHS " . number_format($refundAmount, 2) . " has been credited to {$destination}.";
                        $smsService->sendSms($user->phone, $message);
                    }
                }
            }
        }

        // Send SMS notifications if status changed to completed
        if ($request->status === 'completed') {
            $smsService = new MoolreSmsService();
            foreach ($orders as $order) {
                if ($order->status !== 'completed' && $order->user->phone) {
                    $firstProduct = $order->products->first();
                    $dataSize = '';
                    if ($firstProduct->pivot->product_variant_id) {
                        $variant = \App\Models\ProductVariant::find($firstProduct->pivot->product_variant_id);
                        if ($variant && isset($variant->variant_attributes['size'])) {
                            $dataSize = strtoupper($variant->variant_attributes['size']) . ' ';
                        }
                    }
                    $message = "Your order #{$order->id} for {$dataSize}{$firstProduct->name} to {$order->beneficiary_number} ({$order->network}) has been completed. Total: GHS " . number_format($order->total, 2);
                    $smsService->sendSms($order->user->phone, $message);
                }
            }
        }

        return redirect()->back()->with('success', "Updated {$updatedCount} order(s) successfully.");
    }

    private function isShopOrder(Order $order): bool
    {
        return $order->order_source === 'shop' || (bool) $order->is_guest_order;
    }

    private function creditShopCancellationToCommissions(Order $order, float $amount): void
    {
        $product = $order->products()->first();
        $agentId = $order->agent_id ?? $order->user_id;

        if (!$product || !$agentId) {
            throw new \RuntimeException("Cannot credit cancelled shop order #{$order->id} to commissions without an agent and product.");
        }

        Commission::create([
            'agent_id' => $agentId,
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_variant_id' => $product->pivot->product_variant_id,
            'base_price' => 0,
            'agent_price' => $amount,
            'commission_amount' => $amount,
            'quantity' => 1,
            'status' => 'available',
            'available_at' => now(),
        ]);
    }

    /**
     * Display the admin transactions page.
     */
    public function transactions(Request $request)
    {
        $transactions = Transaction::with('user', 'order.user')->latest();

        if ($request->has('type') && $request->input('type') !== '') {
            $transactions->where('type', $request->input('type'));
        }

        return Inertia::render('Admin/Transactions', [
            'transactions' => $transactions->paginate(10)->appends($request->query()),
            'filterType' => $request->input('type', ''),
        ]);
    }

    /**
     * Store a new user.
     */
    public function storeUser(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8',
            'role' => 'required|string|in:customer,agent,admin,dealer',
        ]);

        User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => bcrypt($request->password),
            'role' => $request->role,
        ]);

        return redirect()->route('admin.users');
    }

    /**
     * Update the user's role.
     */
    public function updateUserRole(Request $request, User $user)
    {
        $request->validate([
            'role' => 'required|string|in:customer,agent,admin,dealer',
        ]);

        $user->update([
            'role' => $request->role,
        ]);

        return redirect()->route('admin.users');
    }

    /**
     * Delete the user.
     */
    public function deleteUser(User $user)
    {
        $user->delete();

        return redirect()->route('admin.users');
    }

    /**
     * Credit user's wallet.
     */
    public function creditWallet(Request $request, User $user, MoolreSmsService $smsService)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.01',
        ]);

        $amount = $request->amount;
        
        DB::transaction(function () use ($user, $amount) {
            $balanceBefore = $user->wallet_balance;
            // Update user wallet balance
            $user->increment('wallet_balance', $amount);
            
            // Create transaction record
            Transaction::create([
                'user_id' => $user->id,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceBefore + $amount,
                'status' => 'completed',
                'type' => 'admin_credit',
                'description' => 'Wallet credited by admin',
                'reference' => 'ADMIN_CREDIT_' . time() . '_' . $user->id,
            ]);
        });

        // Send SMS notification
        $message = "Your wallet has been credited with GHS " . number_format($amount, 2) . ". New balance: GHS " . number_format($user->wallet_balance, 2);
        $smsService->sendSms($user->phone, $message);

        return redirect()->route('admin.users')->with('success', 'Wallet credited successfully.');
    }

    /**
     * Debit user's wallet.
     */
    public function debitWallet(Request $request, User $user, MoolreSmsService $smsService)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.01',
        ]);

        if ($user->wallet_balance < $request->amount) {
            return redirect()->route('admin.users')->with('error', 'Insufficient wallet balance.');
        }

        $amount = $request->amount;
        
        DB::transaction(function () use ($user, $amount) {
            $balanceBefore = $user->wallet_balance;
            // Update user wallet balance
            $user->decrement('wallet_balance', $amount);
            
            // Create transaction record
            Transaction::create([
                'user_id' => $user->id,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceBefore - $amount,
                'status' => 'completed',
                'type' => 'admin_debit',
                'description' => 'Wallet debited by admin',
                'reference' => 'ADMIN_DEBIT_' . time() . '_' . $user->id,
            ]);
        });

        // Send SMS notification
        $message = "Your wallet has been debited with GHS " . number_format($amount, 2) . ". New balance: GHS " . number_format($user->wallet_balance, 2);
        $smsService->sendSms($user->phone, $message);

        return redirect()->route('admin.users')->with('success', 'Wallet debited successfully.');
    }

    /**
     * Store a new product.
     */
    public function storeProduct(Request $request)
    {
        \Log::info('=== STORE PRODUCT REQUEST START ===');
        \Log::info('Request Method:', [$request->method()]);
        \Log::info('Request URL:', [$request->url()]);
        \Log::info('Request Headers:', $request->headers->all());
        \Log::info('Store Product Request Data:', $request->all());
        \Log::info('Request Input Count:', [count($request->all())]);
        \Log::info('complete request',[$request->all()]);
        
        try {
            \Log::info('Starting validation...');
            $request->validate([
                'name' => 'required|string|max:255',
                'network' => 'required|in:MTN,Telecel,Ishare,Bigtime',
                'description' => 'required|string|max:255',
                'expiry' => 'required|in:non expiry,30 days,24 hours',
                'product_type' => 'required|in:agent_product,customer_product,dealer_product',
                'variants' => 'required|array|min:1',
                'variants.*.price' => 'required|numeric|min:0',
                'variants.*.quantity' => 'required|string',
                'variants.*.status' => 'required|in:IN STOCK,OUT OF STOCK',
            ]);
            \Log::info('Validation passed successfully');
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Validation failed:', $e->errors());
            throw $e;
        }

        try {
            \Log::info('Creating product with data:', [
                'name' => $request->name,
                'network' => $request->network,
                'description' => $request->description,
                'expiry' => $request->expiry,
                'product_type' => $request->product_type,
                'has_variants' => count($request->variants) > 1,
            ]);
            
            $product = Product::create([
                'name' => $request->name,
                'network' => $request->network,
                'description' => $request->description,
                'expiry' => $request->expiry,
                'product_type' => $request->product_type,
                'has_variants' => count($request->variants) > 1,
            ]);

            \Log::info('Product created with ID: ' . $product->id);

            foreach ($request->variants as $index => $variantData) {
                \Log::info('Creating variant ' . ($index + 1) . ':', $variantData);
                
                ProductVariant::create([
                    'product_id' => $product->id,
                    'price' => $variantData['price'],
                    'quantity' => $variantData['quantity'],
                    'status' => $variantData['status'],
                    'variant_attributes' => ['size' => $variantData['quantity']],
                ]);
            }

            \Log::info('Product and variants created successfully');
            return redirect()->route('admin.products')->with('success', 'Product created successfully.');
        } catch (\Exception $e) {
            \Log::error('=== PRODUCT CREATION FAILED ===');
            \Log::error('Error message: ' . $e->getMessage());
            \Log::error('Error file: ' . $e->getFile() . ':' . $e->getLine());
            \Log::error('Stack trace: ' . $e->getTraceAsString());
            \Log::error('Request data at time of error:', $request->all());
            return redirect()->back()->withErrors(['error' => 'Failed to create product: ' . $e->getMessage()])->withInput();
        }
        
        \Log::info('=== STORE PRODUCT REQUEST END ===');
    }

    /**
     * Update a product.
     */
    public function updateProduct(Request $request, Product $product)
    {
        \Log::info('Update Product Request Data:', $request->all());
        \Log::info('Updating product ID: ' . $product->id);
        
        $request->validate([
            'name' => 'required|string|max:255',
            'network' => 'required|in:MTN,Telecel,Ishare,Bigtime',
            'description' => 'required|string|max:255',
            'expiry' => 'required|in:non expiry,30 days,24 hours',
            'product_type' => 'required|in:agent_product,customer_product,dealer_product',
            'variants' => 'required|array|min:1',
            'variants.*.price' => 'required|numeric|min:0',
            'variants.*.quantity' => 'required|string',
            'variants.*.status' => 'required|in:IN STOCK,OUT OF STOCK',
        ]);

        try {
            \DB::transaction(function () use ($request, $product) {
                $product->update([
                    'name' => $request->name,
                    'network' => $request->network,
                    'description' => $request->description,
                    'expiry' => $request->expiry,
                    'product_type' => $request->product_type,
                    'has_variants' => count($request->variants) > 1,
                ]);

                $existingVariants = $product->variants;
                $requestVariants = collect($request->variants);

                // Update existing variants or create new ones
                $requestVariants->each(function ($variantData, $index) use ($product, $existingVariants) {
                    if (isset($existingVariants[$index])) {
                        // Update existing variant
                        $existingVariants[$index]->update([
                            'price' => $variantData['price'],
                            'quantity' => $variantData['quantity'],
                            'status' => $variantData['status'],
                            'variant_attributes' => ['size' => $variantData['quantity']],
                        ]);
                    } else {
                        // Create new variant
                        $product->variants()->create([
                            'price' => $variantData['price'],
                            'quantity' => $variantData['quantity'],
                            'status' => $variantData['status'],
                            'variant_attributes' => ['size' => $variantData['quantity']],
                        ]);
                    }
                });

                // Delete excess variants if any
                if ($existingVariants->count() > $requestVariants->count()) {
                    $variantsToDelete = $existingVariants->slice($requestVariants->count());
                    foreach ($variantsToDelete as $variant) {
                        $variant->delete();
                    }
                }
            });

            return redirect()->route('admin.products')->with('success', 'Product updated successfully.');
        } catch (\Exception $e) {
            \Log::error('Failed to update product: ' . $e->getMessage());
            return redirect()->back()->withErrors(['error' => 'Failed to update product: ' . $e->getMessage()])->withInput();
        }
    }

    /**
     * Update stock status for all variants of a product.
     */
    public function updateProductStock(Request $request, Product $product)
    {
        $request->validate([
            'status' => 'required|in:IN STOCK,OUT OF STOCK',
        ]);

        $product->variants()->update(['status' => $request->status]);

        return redirect()->back()->with('success', "All variants set to {$request->status}.");
    }

    /**
     * Delete a product.
     */
    public function deleteProduct(Product $product)
    {
        $product->delete();
        return redirect()->route('admin.products');
    }

    /**
     * Display user transaction history.
     */
    public function userTransactions(Request $request, User $user)
    {
        $query = Transaction::where('user_id', $user->id)
            ->with('order')
            ->latest();

        if ($request->filled('type') && $request->type !== 'all') {
            $query->where('type', $request->type);
        }

        $transactions = $query->paginate(20)->appends($request->query());

        // Calculate topup statistics
        $totalTopupAmount = Transaction::where('user_id', $user->id)
            ->whereIn('type', ['wallet_topup', 'admin_credit', 'topup', 'credit', 'wallet_credit'])
            ->sum('amount');
        
        $completedTopupAmount = Transaction::where('user_id', $user->id)
            ->whereIn('type', ['wallet_topup', 'admin_credit', 'topup', 'credit', 'wallet_credit'])
            ->where('status', 'completed')
            ->sum('amount');
        
        $todaysTopup = Transaction::where('user_id', $user->id)
            ->whereIn('type', ['wallet_topup', 'admin_credit', 'topup', 'credit', 'wallet_credit'])
            ->whereDate('created_at', today())
            ->sum('amount');
        
        // Calculate order statistics
        $totalOrders = Order::where('user_id', $user->id)->count();
        $totalSales = Order::where('user_id', $user->id)->sum('total');
        
        $todaysSales = Order::where('user_id', $user->id)
            ->whereDate('created_at', today())
            ->sum('total');
        
        return Inertia::render('Admin/UserTransactions', [
            'user' => $user,
            'transactions' => $transactions,
            'filters' => $request->only(['type']),
            'stats' => [
                'completedTopupAmount' => $completedTopupAmount,
                'todaysTopup' => $todaysTopup,
                'totalOrders' => $totalOrders,
                'totalSales' => $totalSales,
                'todaysSales' => $todaysSales,
            ],
        ]);
    }

    /**
     * Export selected orders to CSV.
     */
    public function exportOrders(Request $request)
    {
        $request->validate([
            'order_ids' => 'required|array|min:1',
            'order_ids.*' => 'exists:orders,id',
        ]);

        $orders = Order::with(['products' => function($query) {
            $query->withPivot('quantity', 'beneficiary_number', 'product_variant_id');
        }])->select('*')->whereIn('id', $request->order_ids)->get();

        $filename = 'orders_' . date('Y-m-d_H-i-s') . '.csv';
        
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function() use ($orders) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['Number', 'Volume']);
            
            foreach ($orders as $order) {
                foreach ($order->products as $product) {
                    $volume = 0;
                    
                    // Get size from product variant if available
                    if ($product->pivot->product_variant_id) {
                        $variant = ProductVariant::find($product->pivot->product_variant_id);
                        if ($variant && isset($variant->variant_attributes['size'])) {
                            $volume = preg_replace('/gb/i', '', $variant->variant_attributes['size']);
                        }
                    }
                    
                    // Fallback to quantity if no variant size found
                    if (!$volume) {
                        $volume = $product->pivot->quantity ?? 0;
                    }
                    
                    $beneficiaryNumber = (string) (
                        $product->pivot->beneficiary_number
                        ?? $order->beneficiary_number
                        ?? 'N/A'
                    );
                    // Older records may have been stored after a numeric conversion removed the zero.
                    if (preg_match('/^\d{9}$/', $beneficiaryNumber)) {
                        $beneficiaryNumber = '0' . $beneficiaryNumber;
                    }

                    // Excel otherwise treats phone numbers as numbers and drops the leading zero.
                    if (preg_match('/^0\d+$/', $beneficiaryNumber)) {
                        $beneficiaryNumber = '="' . $beneficiaryNumber . '"';
                    }

                    fputcsv($file, [
                        $beneficiaryNumber,
                        $volume
                    ]);
                }
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Export selected orders as an Excel workbook with beneficiary numbers stored as text.
     */
    public function exportOrdersExcel(Request $request)
    {
        $validated = $request->validate([
            'order_ids' => 'required|array|min:1',
            'order_ids.*' => 'exists:orders,id',
        ]);

        $rows = $this->getOrderExportRows($validated['order_ids']);
        $sheetRows = [];
        $sheetRows[] = '<row r="1"><c r="A1" t="inlineStr"><is><t>Number</t></is></c><c r="B1" t="inlineStr"><is><t>Volume</t></is></c></row>';

        foreach ($rows as $index => [$beneficiaryNumber, $volume]) {
            $rowNumber = $index + 2;
            $numberXml = htmlspecialchars((string) $beneficiaryNumber, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $volumeXml = htmlspecialchars((string) $volume, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $numberCell = preg_match('/^0\d{9}$/', (string) $beneficiaryNumber)
                ? '<c r="A' . $rowNumber . '" s="1"><v>' . substr((string) $beneficiaryNumber, 1) . '</v></c>'
                : '<c r="A' . $rowNumber . '" t="inlineStr"><is><t>' . $numberXml . '</t></is></c>';
            $volumeCell = is_numeric($volume)
                ? '<c r="B' . $rowNumber . '"><v>' . $volumeXml . '</v></c>'
                : '<c r="B' . $rowNumber . '" t="inlineStr"><is><t>' . $volumeXml . '</t></is></c>';

            // The custom number format preserves the leading zero even in viewers that coerce text to numbers.
            $sheetRows[] = '<row r="' . $rowNumber . '">' . $numberCell . $volumeCell . '</row>';
        }

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . implode('', $sheetRows) . '</sheetData></worksheet>';
        $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Orders" sheetId="1" r:id="rId1"/></sheets></workbook>';

        $tempFile = tempnam(sys_get_temp_dir(), 'orders_');
        $zip = new \ZipArchive();
        if ($tempFile === false || $zip->open($tempFile, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Unable to create the Excel export file.');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', $workbookXml);
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="0000000000"/></numFmts>'
            . '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="1"><fill><patternFill patternType="none"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->close();

        $filename = 'orders_' . date('Y-m-d_H-i-s') . '.xlsx';
        return response()->download($tempFile, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** Build the shared Number and Volume rows for CSV and Excel exports. */
    private function getOrderExportRows(array $orderIds): array
    {
        $orders = Order::with(['products' => function ($query) {
            $query->withPivot('quantity', 'beneficiary_number', 'product_variant_id');
        }])->whereIn('id', $orderIds)->get();

        $rows = [];
        foreach ($orders as $order) {
            foreach ($order->products as $product) {
                $volume = 0;
                if ($product->pivot->product_variant_id) {
                    $variant = ProductVariant::find($product->pivot->product_variant_id);
                    if ($variant && isset($variant->variant_attributes['size'])) {
                        $volume = preg_replace('/gb/i', '', $variant->variant_attributes['size']);
                    }
                }
                if (!$volume) {
                    $volume = $product->pivot->quantity ?? 0;
                }

                $beneficiaryNumber = (string) (
                    $product->pivot->beneficiary_number
                    ?? $order->beneficiary_number
                    ?? 'N/A'
                );
                if (preg_match('/^\d{9}$/', $beneficiaryNumber)) {
                    $beneficiaryNumber = '0' . $beneficiaryNumber;
                }

                $rows[] = [$beneficiaryNumber, $volume];
            }
        }

        return $rows;
    }

    /**
     * Display AFA orders page.
     */
    public function afaOrders(Request $request)
    {
        $query = \App\Models\AFAOrders::with(['afaproduct', 'user'])->latest();

        if ($request->filled('search')) {
            $query->where('phone', 'like', '%' . $request->search . '%');
        }

        $afaOrders = $query->get()
            ->filter(fn($order) => $order->user !== null && $order->afaproduct !== null)
            ->values();
        
        return Inertia::render('Admin/AFAOrders', [
            'afaOrders' => $afaOrders,
            'filters' => ['search' => $request->search],
        ]);
    }

    /**
     * Update AFA order status.
     */
    public function updateAfaOrderStatus(Request $request, \App\Models\AFAOrders $order)
    {
        $request->validate([
            'status' => 'required|string|in:PENDING,PROCESSING,COMPLETED,CANCELLED',
        ]);

        $order->update(['status' => $request->status]);

        return redirect()->back()->with('success', 'AFA order status updated successfully.');
    }

    /**
     * Toggle Jaybart order pusher functionality.
     */
    public function toggleJaybartOrderPusher(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('jaybart_order_pusher_enabled', $enabled ? '1' : '0');
        
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Jaybart order pusher {$status} successfully.");
    }

    /**
     * Toggle CodeCraft order pusher functionality.
     */
    public function toggleCodecraftOrderPusher(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('codecraft_order_pusher_enabled', $enabled ? '1' : '0');
        
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "CodeCraft order pusher {$status} successfully.");
    }

    /**
     * Toggle Jesco order pusher functionality.
     */
    public function toggleJescoOrderPusher(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('jesco_order_pusher_enabled', $enabled ? '1' : '0');
        
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Jesco order pusher {$status} successfully.");
    }

    /**
     * Toggle EasyData order pusher functionality.
     */
    public function toggleEasydataOrderPusher(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('easydata_order_pusher_enabled', $enabled ? '1' : '0');
        
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "EasyData order pusher {$status} successfully.");
    }

    /**
     * Toggle Skanka5 order pusher functionality.
     */
    public function toggleSkanka5OrderPusher(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('skanka5_order_pusher_enabled', $enabled ? '1' : '0');
        
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Skanka5 order pusher {$status} successfully.");
    }

    /**
     * Toggle Skanka5 Telecel order pusher functionality.
     */
    public function toggleSkanka5TelecelOrderPusher(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('skanka5_telecel_order_pusher_enabled', $enabled ? '1' : '0');
        
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Skanka5 Telecel order pusher {$status} successfully.");
    }

    /**
     * Toggle CodeCraft MTN order pusher functionality.
     */
    public function toggleCodecraftMtnOrderPusher(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('codecraft_mtn_order_pusher_enabled', $enabled ? '1' : '0');
        
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "CodeCraft MTN order pusher {$status} successfully.");
    }

    /**
     * Toggle Dataflow order pusher functionality.
     */
    public function toggleDataflowOrderPusher(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('dataflow_order_pusher_enabled', $enabled ? '1' : '0');
        
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Dataflow order pusher {$status} successfully.");
    }

    /**
     * Toggle MasterNet DataHub order pusher functionality.
     */
    public function toggleSuccessBizHubOrderPusher(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('successbizhub_order_pusher_enabled', $enabled ? '1' : '0');
        
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "MasterNet DataHub order pusher {$status} successfully.");
    }

    /**
     * Toggle MasterNetGh order pusher functionality.
     */
    public function toggleMasterNetGhOrderPusher(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('masternetgh_order_pusher_enabled', $enabled ? '1' : '0');

        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "MasterNetGh New order pusher {$status} successfully.");
    }

    /**
     * Toggle Bundle Portal MTN order pusher.
     */
    public function toggleBundlePortalMtnApi(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('bundleportal_mtn_api_enabled', $enabled ? '1' : '0');

        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Bundle Portal MTN order pusher {$status} successfully.");
    }

    public function toggleBundlePortalMtn2Api(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('bundleportal_mtn_2_api_enabled', $enabled ? '1' : '0');
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Bundle Portal MTN 2 order pusher {$status} successfully.");
    }

    public function toggleBundlePortalMtn3Api(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('bundleportal_mtn_3_api_enabled', $enabled ? '1' : '0');
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Bundle Portal MTN 3 order pusher {$status} successfully.");
    }

    public function toggleBundlePortalMtnExpressApi(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('bundleportal_mtn_express_api_enabled', $enabled ? '1' : '0');
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Bundle Portal MTN Express order pusher {$status} successfully.");
    }

    public function toggleBundlePortalMtnExpress2Api(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('bundleportal_mtn_express_2_api_enabled', $enabled ? '1' : '0');
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Bundle Portal MTN Express 2 order pusher {$status} successfully.");
    }

    public function toggleBundlePortalMtnExpress3Api(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('bundleportal_mtn_express_3_api_enabled', $enabled ? '1' : '0');
        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Bundle Portal MTN Express 3 order pusher {$status} successfully.");
    }

    public function toggleJescoMtnExpressOrderPusher(Request $request)
    {
        $enabled = $request->boolean('enabled');
        Setting::set('jesco_mtn_express_order_pusher_enabled', $enabled ? '1' : '0');
        return redirect()->back()->with('success', 'Jesco MTN Express order pusher ' . ($enabled ? 'enabled' : 'disabled') . ' successfully.');
    }

    public function toggleSkanka5MtnExpressOrderPusher(Request $request)
    {
        $enabled = $request->boolean('enabled');
        Setting::set('skanka5_mtn_express_order_pusher_enabled', $enabled ? '1' : '0');
        return redirect()->back()->with('success', 'Skanka5 MTN Express order pusher ' . ($enabled ? 'enabled' : 'disabled') . ' successfully.');
    }

    public function toggleMasterNetGhMtnExpressOrderPusher(Request $request)
    {
        $enabled = $request->boolean('enabled');
        Setting::set('masternetgh_mtn_express_order_pusher_enabled', $enabled ? '1' : '0');
        return redirect()->back()->with('success', 'MasterNetGh MTN Express order pusher ' . ($enabled ? 'enabled' : 'disabled') . ' successfully.');
    }

    public function toggleDataflowMtnExpressOrderPusher(Request $request)
    {
        $enabled = $request->boolean('enabled');
        Setting::set('dataflow_mtn_express_order_pusher_enabled', $enabled ? '1' : '0');
        return redirect()->back()->with('success', 'Dataflow MTN Express order pusher ' . ($enabled ? 'enabled' : 'disabled') . ' successfully.');
    }

    /**
     * Toggle Bundle Portal (Telecel/AT/Ishare) order pusher.
     */
    public function toggleBundlePortalApi(Request $request)
    {
        $enabled = $request->input('enabled', false);
        Setting::set('bundleportal_api_enabled', $enabled ? '1' : '0');

        $status = $enabled ? 'enabled' : 'disabled';
        return redirect()->back()->with('success', "Bundle Portal order pusher {$status} successfully.");
    }

    /**
     * Display AFA products page.
     */
    public function afaProducts()
    {
        $afaProducts = \App\Models\AFAProduct::latest()->get();
        
        return Inertia::render('Admin/AFAProducts', [
            'afaProducts' => $afaProducts
        ]);
    }

    /**
     * Store a new AFA product.
     */
    public function storeAfaProduct(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'status' => 'required|in:IN_STOCK,OUT_OF_STOCK',
        ]);

        \App\Models\AFAProduct::create([
            'name' => $request->name,
            'price' => $request->price,
            'status' => $request->status,
        ]);

        return redirect()->back()->with('success', 'AFA product created successfully.');
    }

    /**
     * Update an AFA product.
     */
    public function updateAfaProduct(Request $request, \App\Models\AFAProduct $afaProduct)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'status' => 'required|in:IN_STOCK,OUT_OF_STOCK',
        ]);

        $afaProduct->update([
            'name' => $request->name,
            'price' => $request->price,
            'status' => $request->status,
        ]);

        return redirect()->back()->with('success', 'AFA product updated successfully.');
    }

    /**
     * Delete an AFA product.
     */
    public function deleteAfaProduct(\App\Models\AFAProduct $afaProduct)
    {
        $afaProduct->delete();
        return redirect()->back()->with('success', 'AFA product deleted successfully.');
    }
}
