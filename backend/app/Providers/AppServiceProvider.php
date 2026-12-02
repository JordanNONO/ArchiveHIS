<?php

namespace App\Providers;

use App\Models\CategorieDocument;
use App\Models\DocumentArchive;
use App\Models\Utilisateurs;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Espaces : une tâche mise en file d'attente se souvient de l'espace qui l'a créée et
        // s'exécute dedans (notifications, bulletins de paie, analyse IA…).
        \Illuminate\Support\Facades\Queue::createPayloadUsing(fn () => ['espace_id' => \App\Support\Espaces::courant()]);
        \Illuminate\Support\Facades\Queue::before(function (\Illuminate\Queue\Events\JobProcessing $evenement) {
            \App\Support\Espaces::activerParId($evenement->job->payload()['espace_id'] ?? \App\Support\Espaces::HIS);
        });
        \Illuminate\Support\Facades\Queue::after(fn () => \App\Support\Espaces::reinitialiser());
        \Illuminate\Support\Facades\Queue::failing(fn () => \App\Support\Espaces::reinitialiser());

        // Alias stables pour les relations polymorphiques (shares/favorites),
        // indépendants du nom de classe réel des modèles.
        Relation::enforceMorphMap([
            'document' => DocumentArchive::class,
            'categorie' => CategorieDocument::class,
            'utilisateur' => Utilisateurs::class,
        ]);
    }
}
