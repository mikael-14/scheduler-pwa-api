<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** The association's volunteer types, as they are named (accents and capitals do not matter). */
    private const NAMES = ['voluntario experiente', 'voluntario novo', 'externo'];

    /**
     * Volunteer types (App\Services\RoleAssignment): the roles a person has at most one of, chosen
     * in the PWA when approving someone. The existing ones are marked here by name, only this
     * once; afterwards a super admin marks them in the Roles screen ("Volunteer type").
     */
    public function up(): void
    {
        $roles = config('permission.table_names.roles');

        Schema::table($roles, function (Blueprint $table) {
            $table->boolean('volunteer_type')->default(false);
        });

        $ids = DB::table($roles)->pluck('name', 'id')
            ->filter(fn(string $name) => in_array(Str::lower(Str::ascii(trim($name))), self::NAMES, true))
            ->keys();

        DB::table($roles)->whereIn('id', $ids)->update(['volunteer_type' => true]);
    }

    public function down(): void
    {
        Schema::table(config('permission.table_names.roles'), function (Blueprint $table) {
            $table->dropColumn('volunteer_type');
        });
    }
};
