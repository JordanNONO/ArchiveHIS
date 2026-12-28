<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pai_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pai_dossier_id')->constrained('pai_dossiers')->cascadeOnDelete();
            // Chemin sur le disque des documents (config filesystems.document_disk),
            // jamais servi directement : toute lecture passe par PaiController,
            // qui applique le même contrôle d'accès que le dossier.
            $table->string('chemin');
            $table->string('nom_original');
            $table->unsignedBigInteger('taille')->default(0);
            // SHA-256 du contenu : empêche de joindre deux fois le même fichier
            // au même dossier (import relancé, double envoi).
            $table->char('empreinte', 64);
            $table->foreignId('ajoute_par_id')->nullable()->constrained('utilisateurs')->nullOnDelete();
            $table->timestamps();

            $table->unique(['pai_dossier_id', 'empreinte']);
        });

        Schema::table('pai_dossiers', function (Blueprint $table) {
            // Code client (ex: CLI0236) des PAI repris du classeur papier/scans :
            // clé qui rend l'import rejouable sans créer de doublon.
            $table->string('code_client', 20)->nullable()->unique()->after('hissap_client_id');
        });
    }

    public function down(): void
    {
        Schema::table('pai_dossiers', function (Blueprint $table) {
            $table->dropUnique(['code_client']);
            $table->dropColumn('code_client');
        });

        Schema::dropIfExists('pai_documents');
    }
};
