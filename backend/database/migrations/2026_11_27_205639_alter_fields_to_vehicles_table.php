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
        Schema::table('vehicles', function (Blueprint $table) {
            $table->unsignedBigInteger('agreement_purchase_id')->nullable()->after('currency_sale_id');
            $table->unsignedBigInteger('agreement_sale_id')->nullable()->after('agreement_purchase_id');

            $table->foreign('agreement_purchase_id')->references('id')->on('agreements')->onDelete('cascade');
            $table->foreign('agreement_sale_id')->references('id')->on('agreements')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn('agreement_purchase_id');
            $table->dropColumn('agreement_sale_id');
        });
    }
};
