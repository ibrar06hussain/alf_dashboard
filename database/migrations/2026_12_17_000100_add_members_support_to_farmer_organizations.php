<?php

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
        if (Schema::hasTable('farmer_organizations') && ! Schema::hasColumn('farmer_organizations', 'members_count')) {
            Schema::table('farmer_organizations', function (Blueprint $table) {
                $table->unsignedInteger('members_count')->default(0)->after('focal_person_raw');
            });
        }

        if (! Schema::hasTable('farmer_organization_members')) {
            Schema::create('farmer_organization_members', function (Blueprint $table) {
                $table->id();
                $table->foreignId('farmer_organization_id')
                    ->constrained('farmer_organizations')
                    ->cascadeOnDelete();
                $table->string('member_name', 150);
                $table->string('father_name', 150)->nullable();
                $table->string('cnic', 20)->nullable()->index();
                $table->string('phone', 30)->nullable();
                $table->string('designation', 100)->nullable();
                $table->boolean('is_focal_person')->default(false);
                $table->timestamps();

                $table->index(['farmer_organization_id', 'member_name'], 'fo_members_org_name_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('farmer_organization_members');

        if (Schema::hasTable('farmer_organizations') && Schema::hasColumn('farmer_organizations', 'members_count')) {
            Schema::table('farmer_organizations', function (Blueprint $table) {
                $table->dropColumn('members_count');
            });
        }
    }
};
