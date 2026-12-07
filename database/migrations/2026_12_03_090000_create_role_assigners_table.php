<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who can give each role (App\Services\RoleAssignment): role_id is given by members of
     * assigner_role_id. Empty for a role = open: anyone allowed to give roles gives it. Starts empty:
     * a super admin protects roles in the Roles screen ("Can be assigned by").
     */
    public function up(): void
    {
        $roles = config('permission.table_names.roles');

        Schema::create('role_assigners', function (Blueprint $table) use ($roles) {
            $table->foreignId('role_id')->constrained($roles)->cascadeOnDelete();
            $table->foreignId('assigner_role_id')->constrained($roles)->cascadeOnDelete();
            $table->primary(['role_id', 'assigner_role_id']);
            $table->index('assigner_role_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_assigners');
    }
};
