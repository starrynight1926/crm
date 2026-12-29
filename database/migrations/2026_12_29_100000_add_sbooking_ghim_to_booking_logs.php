<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Booking đang được admin ghim bên sbooking: CRM không tự hủy khi khách trễ. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_logs', fn (Blueprint $t) => $t->boolean('sbooking_ghim')->default(false));
    }

    public function down(): void
    {
        Schema::table('booking_logs', fn (Blueprint $t) => $t->dropColumn('sbooking_ghim'));
    }
};
