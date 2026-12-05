<?php

namespace App\Services;

use App\Models\Order;
use App\Models\AgentProduct;
use App\Models\Setting;
use App\Services\OrderPusherService;
use App\Services\CodeCraftOrderPusherService;
use App\Services\CodeCraftMtnOrderPusherService;
use App\Services\JescoOrderPusherService;
use App\Services\EasyDataOrderPusherService;
use App\Services\Skanka5OrderPusherService;
use App\Services\Skanka5OrderPusherTelecelService;
use App\Services\DataflowOrderPusherService;
use App\Services\MasterNetOrderPusherService;
use App\Services\MasterNetGhOrderPusherService;
use App\Services\BundlePortalOrderPusherService;
use App\Services\BundlePortalMtnPusherDispatcher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PaystackGuestService
{
    private $secretKey;
    private $publicKey;

    public function __construct()
    {
        $this->secretKey = config('services.paystack.secret_key');
        $this->publicKey = config('services.paystack.public_key');
    }

    public function initializePayment($email, $amount, $agentProductId, $beneficiaryNumber)
    {
        $reference = 'guest_' . Str::random(10) . '_' . time();
        
        // Ensure amount is exactly what the customer should pay (no additional fees)
        $amountInKobo = (int) round(floatval($amount) * 100);
        
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->secretKey,
            'Content-Type' => 'application/json',
        ])->post('https://api.paystack.co/transaction/initialize', [
            'email' => $email,
            'amount' => $amountInKobo, // Use exact amount without any additional fees
            'reference' => $reference,
            'callback_url' => route('guest.payment.callback'),
            'metadata' => [
                'agent_product_id' => $agentProductId,
                'beneficiary_number' => $beneficiaryNumber,
                'buyer_email' => $email
            ]
        ]);

        if ($response->successful()) {
            return [
                'status' => true,
                'data' => $response->json()['data'],
                'reference' => $reference
            ];
        }

        return [
            'status' => false,
            'message' => 'Payment initialization failed'
        ];
    }

    public function verifyPayment($reference)
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->secretKey,
            ])->get("https://api.paystack.co/transaction/verify/{$reference}");

            if ($response->successful()) {
                $data = $response->json()['data'];
                
                if ($data['status'] === 'success') {
                    $result = $this->createGuestOrder($data);
                    
                    \Log::info('Order creation result', [
                        'reference' => $reference,
                        'result_status' => $result['status'] ?? false,
                        'result_keys' => array_keys($result),
                        'has_order' => isset($result['order']),
                        'has_shop_slug' => isset($result['shop_slug'])
                    ]);
                    
                    // Ensure shop_slug is set in result
                    if ($result['status'] && isset($result['order']) && !isset($result['shop_slug'])) {
                        $agentProduct = AgentProduct::with('agentShop')->find($data['metadata']['agent_product_id']);
                        if ($agentProduct && $agentProduct->agentShop) {
                            $result['shop_slug'] = $agentProduct->agentShop->slug;
                            \Log::info('Added missing shop_slug to result', [
                                'shop_slug' => $result['shop_slug']
                            ]);
                        }
                    }
                    
                    return $result;
                }
            }
            
            return ['status' => false, 'message' => 'Payment verification failed'];
        } catch (\Exception $e) {
            \Log::error('Payment verification exception', [
                'reference' => $reference,
                'error' => $e->getMessage()
            ]);
            return ['status' => false, 'message' => 'Payment verification error: ' . $e->getMessage()];
        }
    }

    private function createGuestOrder($paymentData)
    {
        try {
            $metadata = $paymentData['metadata'];
            
            $agentProduct = AgentProduct::with(['product', 'productVariant', 'agentShop.agent'])->find($metadata['agent_product_id']);
            
            if (!$agentProduct) {
                \Log::error('Agent product not found', ['agent_product_id' => $metadata['agent_product_id']]);
                return ['status' => false, 'message' => 'Product not found'];
            }
            
            if (!$agentProduct->agentShop) {
                \Log::error('Agent shop not found for product', ['agent_product_id' => $metadata['agent_product_id']]);
                return ['status' => false, 'message' => 'Shop not found for product'];
            }

            // Convert amount from kobo to cedis
            $orderAmount = $paymentData['amount'] / 100;
            
            // Verify the payment amount is reasonable for the product price (allow for Paystack charges)
            $expectedAmount = floatval($agentProduct->agent_price);
            $priceDifference = $orderAmount - $expectedAmount;
            $maxAllowedDifference = min($expectedAmount * 0.05, 2.00);
            
            if ($priceDifference < -0.50 || $priceDifference > $maxAllowedDifference) {
                \Log::error('Price mismatch', [
                    'order_amount' => $orderAmount,
                    'expected_amount' => $expectedAmount,
                    'difference' => $priceDifference,
                    'max_allowed' => $maxAllowedDifference
                ]);
                return [
                    'status' => false, 
                    'message' => 'Payment amount (GHS ' . number_format($orderAmount, 2) . 
                        ') does not reasonably match product price (GHS ' . number_format($expectedAmount, 2) . ')'
                ];
            }

            // Use DB transaction with lock to prevent duplicate orders for same payment reference
            $result = \Illuminate\Support\Facades\DB::transaction(function () use ($paymentData, $metadata, $agentProduct, $orderAmount) {
                // Lock check: re-query with lock to prevent race condition
                $existingOrder = Order::where('payment_reference', $paymentData['reference'])
                    ->lockForUpdate()
                    ->first();

                if ($existingOrder) {
                    if ($existingOrder->agent_id == $agentProduct->agentShop->user_id) {
                        return [
                            'status' => true,
                            'order' => $existingOrder,
                            'shop_slug' => $agentProduct->agentShop->slug,
                            'message' => 'Order already exists for this payment'
                        ];
                    } else {
                        $correctShop = \App\Models\UserShop::where('user_id', $existingOrder->agent_id)
                            ->where('is_active', true)
                            ->first();
                        
                        return [
                            'status' => false, 
                            'message' => 'This payment reference has already been used for an order with another agent.',
                            'redirect_url' => $correctShop ? route('shop.show', $correctShop->slug) : null
                        ];
                    }
                }

                $order = Order::create([
                    'user_id' => $agentProduct->agentShop->user_id,
                    'agent_id' => $agentProduct->agentShop->user_id,
                    'total' => $orderAmount,
                    'total_amount' => $orderAmount,
                    'status' => 'pending',
                    'payment_method' => 'paystack',
                    'payment_reference' => $paymentData['reference'],
                    'buyer_email' => $metadata['buyer_email'],
                    'beneficiary_number' => $metadata['beneficiary_number'],
                    'network' => $agentProduct->product->network,
                    'is_guest_order' => true,
                    'order_source' => 'shop'
                ]);

                $order->products()->attach($agentProduct->product_id, [
                    'quantity' => 1,
                    'price' => $orderAmount,
                    'beneficiary_number' => $metadata['beneficiary_number'],
                    'product_variant_id' => $agentProduct->product_variant_id,
                ]);

                if ($agentProduct->commission_amount > 0) {
                    $agentProduct->agentShop->agent->commissions()->create([
                        'order_id' => $order->id,
                        'product_id' => $agentProduct->product_id,
                        'product_variant_id' => $agentProduct->product_variant_id,
                        'base_price' => $agentProduct->productVariant->price ?? 0,
                        'agent_price' => $agentProduct->agent_price,
                        'commission_amount' => $agentProduct->commission_amount,
                        'quantity' => 1,
                        'status' => 'available',
                        'available_at' => now()
                    ]);
                }

                return [
                    'status' => true,
                    'order' => $order,
                    'shop_slug' => $agentProduct->agentShop->slug,
                    'message' => 'Order created successfully'
                ];
            });

            // Push to external APIs outside the transaction
            if ($result['status'] && isset($result['order']) && $result['message'] === 'Order created successfully') {
                $this->pushOrderToExternalApis($result['order']);
            }

            return $result;
        } catch (\Exception $e) {
            \Log::error('Order creation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return [
                'status' => false, 
                'message' => 'Failed to create order: ' . $e->getMessage()
            ];
        }
    }

    private function pushOrderToExternalApis(Order $order)
    {
        try {
            if (BundlePortalMtnExpressPusherDispatcher::isExpressOrder($order)) {
                $pushed = (new MtnExpressPusherDispatcher())->push($order);
                \Log::log($pushed ? 'info' : 'warning', 'Guest MTN Express provider dispatch finished', [
                    'order_id' => $order->id,
                    'submitted' => $pushed,
                ]);
                return;
            }

            if (strtolower($order->network) === 'mtn') {
                if ((bool) Setting::get('bundleportal_mtn_api_enabled', 0)
                    || (bool) Setting::get('bundleportal_mtn_2_api_enabled', 0)
                    || (bool) Setting::get('bundleportal_mtn_3_api_enabled', 0)) {
                    $pushed = (new BundlePortalMtnPusherDispatcher())->push($order);
                    \Log::log($pushed ? 'info' : 'warning', 'Shop MTN Bundle Portal push finished', [
                        'order_id' => $order->id,
                        'submitted' => $pushed,
                    ]);
                } elseif ((bool) Setting::get('codecraft_mtn_order_pusher_enabled', 1)) {
                    (new CodeCraftMtnOrderPusherService())->pushOrderToApi($order);
                    \Log::info('Order pushed to CodeCraft MTN API', ['orderId' => $order->id, 'network' => $order->network]);
                } elseif ((bool) Setting::get('dataflow_order_pusher_enabled', 0)) {
                    (new DataflowOrderPusherService())->pushOrderToApi($order);
                    \Log::info('Order pushed to Dataflow API', ['orderId' => $order->id, 'network' => $order->network]);
                } elseif ((bool) Setting::get('easydata_order_pusher_enabled', 1)) {
                    (new EasyDataOrderPusherService())->pushOrderToApi($order);
                    \Log::info('Order pushed to EasyData API', ['orderId' => $order->id, 'network' => $order->network]);
                } elseif ((bool) Setting::get('skanka5_order_pusher_enabled', 1)) {
                    (new Skanka5OrderPusherService())->pushOrderToApi($order);
                    \Log::info('Order pushed to Skanka5 API', ['orderId' => $order->id, 'network' => $order->network]);
                } elseif ((bool) Setting::get('jaybart_order_pusher_enabled', 1)) {
                    (new OrderPusherService())->pushOrderToApi($order);
                    \Log::info('Order pushed to Jaybart API', ['orderId' => $order->id, 'network' => $order->network]);
                }
                if ((bool) Setting::get('successbizhub_order_pusher_enabled', 0)) {
                    (new MasterNetOrderPusherService())->pushOrderToApi($order);
                    \Log::info('Order pushed to MasterNet DataHub API', ['orderId' => $order->id, 'network' => $order->network]);
                }
                if ((bool) Setting::get('masternetgh_order_pusher_enabled', 0)) {
                    (new MasterNetGhOrderPusherService())->pushOrderToApi($order);
                    \Log::info('Order pushed to MasterNetGh New API', ['orderId' => $order->id, 'network' => $order->network]);
                }
                if ((bool) Setting::get('jesco_order_pusher_enabled', 1)) {
                    (new JescoOrderPusherService())->pushOrderToApi($order);
                    \Log::info('Order pushed to Jesco API', ['orderId' => $order->id, 'network' => $order->network]);
                }
            } elseif (in_array(strtolower($order->network), ['telecel', 'ishare', 'bigtime', 'at'])) {
                if ((bool) Setting::get('bundleportal_api_enabled', 0)) {
                    (new BundlePortalOrderPusherService())->pushOrderToApi($order);
                    \Log::info('Order pushed to BundlePortal API', ['orderId' => $order->id, 'network' => $order->network]);
                } elseif (in_array(strtolower($order->network), ['telecel', 'ishare'], true)) {
                    \Log::warning('BundlePortal is disabled; not falling back to CodeCraft for this network', [
                        'orderId' => $order->id,
                        'network' => $order->network,
                    ]);
                } elseif ((bool) Setting::get('codecraft_order_pusher_enabled', 1)) {
                    (new CodeCraftOrderPusherService())->pushOrderToApi($order);
                    \Log::info('Order pushed to CodeCraft API', ['orderId' => $order->id, 'network' => $order->network]);
                }
                if ((bool) Setting::get('skanka5_telecel_order_pusher_enabled', 1)
                    && in_array(strtolower($order->network), ['telecel', 'ishare'], true)) {
                    (new Skanka5OrderPusherTelecelService())->pushOrderToApi($order);
                    \Log::info('Order pushed to Skanka5 API', ['orderId' => $order->id, 'network' => $order->network]);
                }
            } else {
                \Log::info('No enabled order pusher for network', ['orderId' => $order->id, 'network' => $order->network]);
            }
        } catch (\Exception $e) {
            $order->update(['order_pusher_status' => 'failed']);
            \Log::error('Failed to push order to external API', ['orderId' => $order->id, 'network' => $order->network, 'error' => $e->getMessage()]);
        }
    }
}
