<?php

namespace ErnestDefoe\Kiosk\Event;

use ErnestDefoe\Kiosk\Model\Purchase;

class PurchaseEnded
{
    public function __construct(public Purchase $purchase)
    {
    }
}
