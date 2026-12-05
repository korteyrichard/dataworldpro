<?php

namespace App\Services;

use App\Models\Order;

class Skanka5OrderStatusSyncTelecelService
{
    public function syncSingleOrderStatus(Order $order): void
    {
        if (!in_array(strtolower((string) $order->network), ['telecel', 'ishare'], true)) {
            return;
        }

        (new TskconnectOrderStatusSync())->syncSingleOrderStatus($order, strtoupper((string) $order->network));
    }

    public function syncOrderStatuses(): void
    {
        (new TskconnectOrderStatusSync())->syncOrderStatuses('TELECEL');
        (new TskconnectOrderStatusSync())->syncOrderStatuses('ISHARE');
    }
}
