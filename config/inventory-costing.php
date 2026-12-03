<?php

// Prospective FIFO is deliberately OFF until reconciliation and location
// provenance have been reviewed. Do not turn on for multi-location inventory.
return ['fifo' => env('INVENTORY_FIFO_ENABLED', false)];
