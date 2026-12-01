<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * « Ce n'est pas lui » — masquer l'alerte « matériel non restitué » d'une
 * détention précise (demande explicite 2026-12-01).
 *
 * L'alerte rapproche la sortie écrite dans la Fluctuation RH et le détenteur
 * du matériel par le NOM, faute de clé étrangère (voir
 * TelephonieAlertes::materielNonRestitue). Deux homonymes, ou une sortie
 * saisie sur la mauvaise personne, déclenchent donc une fausse alerte qui
 * resterait affichée à vie. On la masque sur la détention (pas sur le nom) :
 * si le même matériel change de mains, une nouvelle détention repart sans
 * masque. Le motif est obligatoire et la personne est gardée — un masque
 * posé sans raison est un oubli que personne ne retrouvera.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telephonie_detentions', function (Blueprint $table) {
            $table->timestamp('alerte_ignoree_le')->nullable();
            $table->string('alerte_ignoree_motif', 255)->nullable();
            $table->foreignId('alerte_ignoree_par_id')->nullable()->constrained('utilisateurs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('telephonie_detentions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('alerte_ignoree_par_id');
            $table->dropColumn(['alerte_ignoree_le', 'alerte_ignoree_motif']);
        });
    }
};
