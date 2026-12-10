<?php

namespace ErnestDefoe\Kiosk\Event;

use ErnestDefoe\Kiosk\Model\Purchase;

class PurchaseRenewed
{
    public function __construct(public Purchase $purchase)
    {
    }
}
