<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('users', 'is_instance_admin')) {
            User::query()
                ->where('is_instance_admin', true)
                ->get()
                ->each(fn (User $user): mixed => $user->assignRole('instance-administrator'));

            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex('users_is_instance_admin_index');
                $table->dropColumn('is_instance_admin');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('users', 'is_instance_admin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_instance_admin')->default(false)->after('country_code')->index();
            });
        }
    }
};
