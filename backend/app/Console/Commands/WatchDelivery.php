<?php

namespace App\Console\Commands;

use App\Domain\Messaging\DeliveryWatch;
use Illuminate\Console\Command;

/** Tells the managers of each workspace about messages that are failing, once per cause per day. */
class WatchDelivery extends Command
{
    protected $signature = 'leadflow:watch-delivery';

    protected $description = 'Alert managers when messages fail to reach customers (one alert per cause per channel per day)';

    public function handle(DeliveryWatch $watch): int
    {
        $this->info('Delivery watch: '.$watch->run().' alerts.');

        return self::SUCCESS;
    }
}
