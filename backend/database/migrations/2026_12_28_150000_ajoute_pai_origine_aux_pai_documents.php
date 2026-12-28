<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pai_documents', function (Blueprint $table) {
            // Vrai pour le PAI d'origine repris à l'import des clients (voir
            // pai:importer-clients) : « Ouvrir » ce document mène à l'éditeur de
            // protocole, où il a été repris, comme le fait « Importer un PAI ».
            // Faux pour une pièce jointe ajoutée ensuite à la main.
            $table->boolean('pai_origine')->default(false)->after('empreinte');
        });

        // Les documents déjà présents viennent tous de l'import des clients.
        DB::table('pai_documents')
            ->whereIn('pai_dossier_id', DB::table('pai_dossiers')->whereNotNull('code_client')->select('id'))
            ->update(['pai_origine' => true]);
    }

    public function down(): void
    {
        Schema::table('pai_documents', function (Blueprint $table) {
            $table->dropColumn('pai_origine');
        });
    }
};
