<?php

namespace App\Message;

final readonly class DeliverNotification
{
    public function __construct(public int $deliveryId)
    {
    }
}
