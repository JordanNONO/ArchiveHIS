<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Les personnes « prévenues » au dépôt d'un document ou d'un courrier.
 *
 * Le choix « Prévenir » (personnes précises) ne servait qu'à envoyer les
 * notifications sur le moment, puis disparaissait : impossible ensuite de
 * retrouver ces personnes dans « Ce qui me concerne » (page À traiter) ni de
 * les proposer à la relance. On le garde ici. Seul un choix de personnes
 * précises est enregistré ; « tout le service » reste la règle par défaut.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_destinataires', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_archive_id')->constrained('document_archives')->cascadeOnDelete();
            $table->foreignId('utilisateur_id')->constrained('utilisateurs')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['document_archive_id', 'utilisateur_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_destinataires');
    }
};
