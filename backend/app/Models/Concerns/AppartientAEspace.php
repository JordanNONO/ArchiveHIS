<?php

namespace App\Models\Concerns;

use App\Support\Espaces;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Cloisonne un modèle par espace : ses requêtes ne ramènent que les lignes de
 * l'espace actif (App\Support\Espaces), et toute ligne créée reçoit cet espace.
 *
 * Un modèle qui accepte des lignes « sans espace » (comptes des Super
 * Administrateurs, valables partout) déclare `espaceGlobalAutorise() = true` :
 * ces lignes restent visibles dans chaque espace.
 *
 * Pour sortir volontairement du filtre : `->withoutGlobalScope('espace')`.
 */
trait AppartientAEspace
{
    public static function bootAppartientAEspace(): void
    {
        static::addGlobalScope('espace', function (Builder $requete) {
            $colonne = $requete->getModel()->getTable() . '.espace_id';
            if (static::espaceGlobalAutorise()) {
                $requete->where(fn ($q) => $q->where($colonne, Espaces::courant())->orWhereNull($colonne));
            } else {
                $requete->where($colonne, Espaces::courant());
            }
        });

        static::creating(function (Model $modele) {
            if (!array_key_exists('espace_id', $modele->getAttributes())) {
                $modele->setAttribute('espace_id', Espaces::courant());
            }
        });
    }

    public static function espaceGlobalAutorise(): bool
    {
        return false;
    }
}
