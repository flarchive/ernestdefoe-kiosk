<?php

namespace ErnestDefoe\Kiosk\Event;

use ErnestDefoe\Kiosk\Model\Purchase;

class PurchaseCanceled
{
    public function __construct(public Purchase $purchase)
    {
    }
}
