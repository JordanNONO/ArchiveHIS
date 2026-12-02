<?php

namespace App\Services;

use App\Models\AppelTelephonique;
use App\Models\DocumentArchive;
use App\Models\RelanceTraitement;
use App\Models\Utilisateurs;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Écrit et relit le journal des relances (document, courrier, appel).
 *
 * Écrit à chaque relance, manuelle (bouton) ou automatique (commandes
 * courriers:relancer et appels:relancer) : c'est ce qui permet à la page « À
 * traiter » de dire QUI a relancé, QUAND et COMBIEN DE FOIS.
 */
class JournalRelances
{
    /** @param string[] $publics les groupes prévenus (ex. ['service', 'admins']) */
    public static function enregistrer(Model $objet, string $mode, ?int $utilisateurId = null, int $destinataires = 0, array $publics = [], ?string $message = null): RelanceTraitement
    {
        return RelanceTraitement::create([
            'document_archive_id' => $objet instanceof DocumentArchive ? $objet->id : null,
            'appel_telephonique_id' => $objet instanceof AppelTelephonique ? $objet->id : null,
            'mode' => $mode,
            'utilisateur_id' => $utilisateurId,
            'destinataires' => $destinataires,
            'publics' => $publics ?: null,
            'message' => $message !== null && trim($message) !== '' ? trim($message) : null,
        ]);
    }

    /**
     * Les relances de plusieurs objets d'un coup, de la plus récente à la plus
     * ancienne, indexées par id d'objet : [id => [[mode, par, quand, destinataires, message], ...]].
     *
     * Journal vide pour un courrier ou un appel dont une relance automatique
     * a eu lieu AVANT le journal : l'ancienne date sert alors d'unique entrée,
     * pour ne pas afficher « jamais relancé » à tort.
     */
    public static function pour(string $type, Collection $objets): array
    {
        $colonne = $type === 'appel' ? 'appel_telephonique_id' : 'document_archive_id';
        $ids = $objets->pluck('id')->all();
        if (empty($ids)) {
            return [];
        }

        $lignes = RelanceTraitement::with('utilisateur.personnels:id,utilisateur_id,nom,prenom')
            ->whereIn($colonne, $ids)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy($colonne);

        $resultat = [];
        foreach ($objets as $objet) {
            $entrees = ($lignes->get($objet->id) ?? collect())->map(fn (RelanceTraitement $r) => [
                'mode' => $r->mode,
                'par' => $r->mode === RelanceTraitement::MODE_MANUELLE ? self::nomDe($r->utilisateur) : null,
                'le' => $r->created_at?->toIso8601String(),
                'destinataires' => (int) $r->destinataires,
                'message' => $r->message,
            ])->values()->all();

            if (empty($entrees)) {
                $ancienne = $type === 'appel' ? ($objet->rappel_appel_envoye_le ?? null) : ($objet->rappel_courrier_envoye_le ?? null);
                if ($ancienne) {
                    $entrees[] = [
                        'mode' => RelanceTraitement::MODE_AUTOMATIQUE,
                        'par' => null,
                        'le' => $ancienne->toIso8601String(),
                        'destinataires' => 0,
                        'message' => null,
                    ];
                }
            }
            $resultat[$objet->id] = $entrees;
        }

        return $resultat;
    }

    /** « Prénom NOM » de la fiche du personnel, à défaut le nom du compte. */
    public static function nomDe(?Utilisateurs $utilisateur): ?string
    {
        if (!$utilisateur) {
            return null;
        }
        $personnel = $utilisateur->relationLoaded('personnels') ? $utilisateur->personnels->first() : $utilisateur->personnels()->first();
        $nom = $personnel ? trim("{$personnel->prenom} {$personnel->nom}") : '';

        return $nom !== '' ? $nom : $utilisateur->nom;
    }
}
