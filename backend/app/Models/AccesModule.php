<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Une partie de l'application accordée à un compte à accès limité, avec son
 * niveau — voir config/acces_modules.php et App\Services\AccesParPartie.
 */
class AccesModule extends Model
{
    protected $table = 'acces_modules';

    public const CONSULTER = 'consulter';

    public const GERER = 'gerer';

    protected $fillable = ['utilisateur_id', 'module', 'niveau'];

    public function utilisateur()
    {
        return $this->belongsTo(Utilisateurs::class, 'utilisateur_id');
    }
}
