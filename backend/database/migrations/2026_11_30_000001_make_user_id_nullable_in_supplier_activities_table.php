<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Activities created by scheduled commands have no user.
     */
    public function up(): void
    {
        Schema::table('supplier_activities', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // The column can't be required again while automatic activities exist
        DB::table('supplier_activities')->whereNull('user_id')->delete();

        Schema::table('supplier_activities', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};
