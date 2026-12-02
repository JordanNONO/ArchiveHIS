<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accès par partie — demande explicite 2026-12-03 : pouvoir créer un compte
 * interne qui n'ouvre QUE certaines parties de l'application (par exemple
 * « Chèques seulement »), sans revenir dans le code ni créer un rôle par cas.
 *
 * Les permissions (rôles) ne font qu'AJOUTER des droits : tout le personnel
 * interne voit déjà par défaut les courriers, les appels, les chèques, le PAI,
 * le personnel, les statistiques... Un rôle « chèques » n'aurait donc rien
 * retiré. Ici on RESTREINT.
 *
 *  - utilisateurs.acces_limite : faux (défaut) = fonctionnement actuel, rien ne
 *    change pour les comptes existants ; vrai = seules les parties listées
 *    ci-dessous s'ouvrent.
 *  - acces_modules : une ligne par partie accordée, avec son niveau
 *    (« consulter » ou « gerer »). Le catalogue des parties est dans
 *    config/acces_modules.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('utilisateurs', function (Blueprint $table) {
            $table->boolean('acces_limite')->default(false);
        });

        Schema::create('acces_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('utilisateur_id')->constrained('utilisateurs')->cascadeOnDelete();
            $table->string('module', 30);
            $table->string('niveau', 10);
            $table->timestamps();

            $table->unique(['utilisateur_id', 'module']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acces_modules');
        Schema::table('utilisateurs', function (Blueprint $table) {
            $table->dropColumn('acces_limite');
        });
    }
};
