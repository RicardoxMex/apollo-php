<?php

use Apollo\Core\Database\Migration;
use Apollo\Core\Database\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teams', function ($table) {
            $table->id();
            $table->string('name', 150);
            $table->string('slug', 100)->unique();
            $table->string('contact', 255)->nullable();
            // Datos del dueño/representante a nivel de equipo; puede no existir
            $table->string('owner_name', 150)->nullable();
            $table->string('owner_email', 255)->nullable();
            $table->string('owner_phone', 30)->nullable();
            $table->string('image', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teams');
    }
};