<?php

namespace ErnestDefoe\Kiosk\Event;

use ErnestDefoe\Kiosk\Model\Purchase;

class PurchaseActivated
{
    public function __construct(public Purchase $purchase)
    {
    }
}
