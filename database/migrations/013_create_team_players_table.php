<?php

use Apollo\Core\Database\Migration;
use Apollo\Core\Database\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_players', function ($table) {
            $table->foreignId('team_id')->constrained('teams')->onDelete('cascade');
            $table->foreignId('player_id')->constrained('players')->onDelete('cascade');
            $table->string('jersey_number', 20)->nullable();
            // Posición de juego en la escuadra (catálogo del deporte); null = sin definir
            $table->string('position', 40)->nullable();
            // 1 = titular, 0 = suplente; null = sin definir (datos previos)
            $table->integer('is_starter')->nullable();
            // 1 = capitán de la escuadra (uno por equipo), 0/null = no
            $table->integer('is_captain')->nullable();
            $table->timestamp('joined_at')->useCurrent();
            $table->timestamp('left_at')->nullable();

            // PK compuesta: un jugador pertenece a un equipo una sola vez
            $table->primaryKey(['team_id', 'player_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_players');
    }
};