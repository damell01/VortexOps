<?php
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
return new class extends Migration {
    public function up(): void { Role::findOrCreate('accounting', 'web'); }
    public function down(): void { Role::where('name','accounting')->where('guard_name','web')->delete(); }
};
