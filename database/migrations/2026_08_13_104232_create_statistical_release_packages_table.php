<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('statistical_release_packages', function (Blueprint $table) {
            $table->id();
            $table->uuid('package_id')->unique();
            $table->string('country_code', 3)->index();
            $table->unsignedBigInteger('accounting_round_id')->nullable()->index();
            $table->string('reference_period', 100)->index();
            $table->json('reference_periods');
            $table->string('version', 50);
            $table->json('scope');
            $table->boolean('is_partial')->default(false);
            $table->json('included_outputs');
            $table->json('excluded_outputs');
            $table->json('domain_gaps')->nullable();
            $table->json('quality_assessment');
            $table->json('limitations')->nullable();
            $table->json('methods')->nullable();
            $table->json('adjustments')->nullable();
            $table->json('provenance');
            $table->json('dependency_manifest');
            $table->string('status', 20)->index();
            $table->boolean('is_current')->default(false)->index();
            $table->foreignId('created_by_user_id')->constrained('users');
            $table->foreignId('reviewer_user_id')->nullable()->constrained('users');
            $table->foreignId('approver_user_id')->nullable()->constrained('users');
            $table->foreignId('approval_work_id')->nullable()->constrained('approval_works');
            $table->timestamp('decided_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('superseded_by_id')->nullable()->constrained('statistical_release_packages');
            $table->timestamp('withdrawn_at')->nullable();
            $table->text('withdrawal_reason')->nullable();
            $table->json('withdrawal_scope')->nullable();
            $table->json('affected_dependencies')->nullable();
            $table->unique(['country_code', 'reference_period', 'version']);
            $table->index(
                ['country_code', 'status', 'is_current', 'decided_at'],
                'statistical_release_packages_current_release_lookup_index',
            );
            $table->timestamps();
        });

        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('CREATE UNIQUE INDEX statistical_release_packages_one_current_per_period ON statistical_release_packages (country_code, reference_period) WHERE is_current = 1');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('statistical_release_packages');
    }
};
