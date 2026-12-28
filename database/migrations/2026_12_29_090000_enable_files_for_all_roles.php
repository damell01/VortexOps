<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Re-enable the module once for installations that opted out during rollout.
        // This preserves all other module settings and document permissions.
        (require __DIR__.'/2026_12_18_100000_turn_on_file_hub.php')->up();
    }

    public function down(): void
    {
        // The previous owner preference is unknown.
    }
};
