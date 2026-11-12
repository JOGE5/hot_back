<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservacion_solicitudes', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('huella', 64);
            $table->foreignId('reservacion_id')->nullable()->constrained('reservaciones')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservacion_solicitudes');
    }
};
