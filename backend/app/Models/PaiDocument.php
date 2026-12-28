<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Document joint à un dossier PAI (PAI d'origine scanné ou Word repris à
 * l'import des dossiers clients, ou ajouté ensuite à la main).
 */
class PaiDocument extends Model
{
    protected $fillable = [
        'pai_dossier_id',
        'chemin',
        'nom_original',
        'taille',
        'empreinte',
        'pai_origine',
        'ajoute_par_id',
    ];

    protected $casts = [
        'pai_origine' => 'boolean',
    ];

    public function dossier(): BelongsTo
    {
        return $this->belongsTo(PaiDossier::class, 'pai_dossier_id');
    }

    public function ajoutePar(): BelongsTo
    {
        return $this->belongsTo(Utilisateurs::class, 'ajoute_par_id');
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->chemin, PATHINFO_EXTENSION));
    }
}
