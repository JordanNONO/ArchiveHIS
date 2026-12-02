<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Adresse e-mail saisie à la main pour un salarié (voir la migration creer_contacts_salaries_paie_table). */
class ContactSalariePaie extends Model
{
    use \App\Models\Concerns\AppartientAEspace;
    protected $table = 'contacts_salaries_paie';

    protected $fillable = ['cle', 'nom', 'mail', 'modifie_par_id'];
}
