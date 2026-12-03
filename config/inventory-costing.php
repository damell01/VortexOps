<?php

// Prospective FIFO is deliberately OFF until reconciliation and location
// provenance have been reviewed. Enable only after all locations are verified.
return ['fifo' => env('INVENTORY_FIFO_ENABLED', false)];
