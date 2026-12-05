<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Log;

class Skanka5OrderPusherTelecelService
{
    public function pushOrderToApi(Order $order): bool
    {
        $network = match (strtolower((string) $order->network)) {
            'telecel' => 'TELECEL',
            'ishare' => 'ISHARE',
            default => null,
        };

        if ($network === null) {
            Log::warning('Skanka5 order pusher received an unsupported network', [
                'order_id' => $order->id,
                'network' => $order->network,
            ]);
            return false;
        }

        return (new TskconnectOrderService())->submitOrder($order, $network);
    }

    public function checkOrderStatus($referenceId): ?array
    {
        return (new TskconnectOrderService())->fetchOrderStatus((string) $referenceId);
    }
}
