<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Une relance envoyée pour un document, un courrier ou un appel — voir la
 * migration creer_relances_traitement_table et App\Services\JournalRelances.
 */
class RelanceTraitement extends Model
{
    use \App\Models\Concerns\AppartientAEspace;
    protected $table = 'relances_traitement';

    public const MODE_AUTOMATIQUE = 'automatique';

    public const MODE_MANUELLE = 'manuelle';

    protected $fillable = [
        'document_archive_id',
        'appel_telephonique_id',
        'mode',
        'utilisateur_id',
        'destinataires',
        'publics',
        'message',
    ];

    protected $casts = [
        'publics' => 'array',
    ];

    public function utilisateur()
    {
        return $this->belongsTo(Utilisateurs::class, 'utilisateur_id');
    }
}
