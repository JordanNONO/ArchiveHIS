<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journal des relances d'un document, d'un courrier ou d'un appel — demande
 * explicite 2026-12-02 (page « À traiter »).
 *
 * Jusqu'ici une relance ne laissait qu'une date : rappel_courrier_envoye_le /
 * rappel_appel_envoye_le, posée par la relance AUTOMATIQUE seulement et
 * écrasée à chaque fois. Impossible de savoir qui a relancé, combien de fois,
 * ni si c'était un humain. Ce journal garde chaque relance, manuelle ou
 * automatique.
 *
 * Un courrier est un document (document_archives), d'où une seule colonne
 * pour les deux ; un appel a la sienne. Les relances d'avant cette
 * migration ne sont pas reconstituées : l'écran retombe sur l'ancienne date
 * « dernière relance automatique » quand le journal est vide.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relances_traitement', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_archive_id')->nullable()->constrained('document_archives')->cascadeOnDelete();
            $table->foreignId('appel_telephonique_id')->nullable()->constrained('appels_telephoniques')->cascadeOnDelete();
            // 'automatique' (commande planifiée) ou 'manuelle' (quelqu'un a cliqué).
            $table->string('mode', 12);
            $table->foreignId('utilisateur_id')->nullable()->constrained('utilisateurs')->nullOnDelete();
            $table->unsignedSmallInteger('destinataires')->default(0);
            // Les groupes choisis à l'envoi (ex. ["service","admins"]).
            $table->json('publics')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();

            $table->index(['document_archive_id', 'created_at']);
            $table->index(['appel_telephonique_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relances_traitement');
    }
};
