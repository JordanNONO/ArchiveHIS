<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Une ligne du tableau de fluctuation RH d'un mois — voir la migration
 * create_fluctuations_rh_tables pour le contexte.
 *
 * Correspondance colonnes du tableur -> champs, par section :
 * - entree     : date d'entrée (date_debut), date de sortie si CDD (date_fin), heures au contrat
 * - stagiaire  : date d'entrée, date de sortie, observations
 * - sortie     : date d'entrée dans l'association (date_debut), date de sortie (date_fin), motif
 * - absence    : période (date_debut/date_fin), motif, observations
 * - avenant    : à compter du (date_debut), heures au contrat
 * - conge      : période, motif (congés payés, sans solde...)
 * - ferie      : date (date_debut), motif (jour férié travaillé)
 * - acompte    : date, montant, observations (échéancier)
 * - retenue    : date, montant, observations
 * - formation  : période, motif (intitulé de la formation)
 * - discipline : date de prise d'effet, motif (avertissement, mise à pied...)
 *
 * La section "dossier" (mise à jour d'une pièce ou d'une information) a été
 * remplacée par les annonces à la paie, qui disent la même chose en portant
 * en plus l'ancienne et la nouvelle valeur, le justificatif et le suivi de
 * transmission — voir AnnoncePaie et la migration creer_annonces_paie_table.
 *
 * La section "telephone" (perte, casse, dépassement de forfait) est partie
 * dans le module Téléphonie le 16/11/2026 : ces incidents portent sur du
 * matériel confié, ils appartiennent au parc et non au mouvement du personnel
 * du mois — voir TelephonieIncident et la migration
 * deplace_section_telephone_vers_telephonie_incidents. Une retenue décidée
 * là-bas continue d'écrire ici, en section "retenue", pour qu'il reste un
 * seul endroit où lire ce qui est retenu sur un salaire.
 */
class FluctuationRh extends Model
{
    use \App\Models\Concerns\AppartientAEspace;
    protected $table = 'fluctuations_rh';

    public const SECTIONS = ['entree', 'stagiaire', 'sortie', 'absence', 'avenant', 'conge', 'ferie', 'acompte', 'retenue', 'formation', 'discipline'];

    protected $fillable = [
        'mois',
        'section',
        'salarie',
        'date_debut',
        'date_fin',
        'periodes',
        'motif',
        'heures',
        'montant',
        'observations',
        'utilisateur_id',
        'modifie_par_id',
        'rappel_essai_envoye_le',
    ];

    protected $casts = [
        'mois' => 'date:Y-m-d',
        'date_debut' => 'date:Y-m-d',
        'date_fin' => 'date:Y-m-d',
        // [{"du":"2026-11-03","au":"2026-11-06"}, ...] pour un conge pose en
        // plusieurs morceaux ; null = une seule periode, decrite par
        // date_debut/date_fin (voir la migration ajoute_periodes).
        'periodes' => 'array',
        'montant' => 'decimal:2',
        'rappel_essai_envoye_le' => 'datetime',
    ];

    public function utilisateur()
    {
        return $this->belongsTo(Utilisateurs::class, 'utilisateur_id');
    }

    public function modifiePar()
    {
        return $this->belongsTo(Utilisateurs::class, 'modifie_par_id');
    }
}
