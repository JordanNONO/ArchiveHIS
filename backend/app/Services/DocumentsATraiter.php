<?php

namespace App\Services;

use App\Enums\StatutDocument;
use App\Models\DocumentArchive;
use App\Models\HistoriqueStatut;
use App\Models\Utilisateurs;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Le périmètre de « N à traiter » pour les DOCUMENTS : un seul endroit pour
 * la règle, partagé par la liste (DocumentController::aTraiterListe) et les
 * compteurs de la page « À traiter » (TraitementController::compteurs).
 *
 * Même périmètre que le compteur du tableau de bord (CategorieController::
 * index) : statuts des groupes « attention » (rejeté, expiré) et « en_cours »
 * (soumis, transmis, en cours de traitement), même règle de visibilité,
 * documents d'un dossier existant. « Tous » retombe donc sur le même nombre.
 *
 * « En retard » = un document EN ATTENTE depuis 7 jours ou plus, OU dont le
 * délai de traitement posé à l'archivage est dépassé.
 */
class DocumentsATraiter
{
    /** Jours d'attente à partir desquels un document en attente est « en retard ». */
    public const JOURS_ATTENTE_RETARD = 7;

    /** Date du dernier CHANGEMENT DE STATUT (un renommage ne remet pas l'attente à zéro), sinon la création. */
    public const DEPUIS_SQL = 'COALESCE(derniers.derniere_date, document_archives.created_at)';

    public function enAttente(): array
    {
        return StatutDocument::parGroupe('en_cours');
    }

    public function rejetes(): array
    {
        return StatutDocument::parGroupe('attention');
    }

    public function perimetre(Utilisateurs $user): Builder
    {
        $dernierChangement = HistoriqueStatut::selectRaw('document_archive_id, MAX(date_changement) as derniere_date')
            ->where('type_evenement', 'statut')
            ->groupBy('document_archive_id');

        $q = DocumentArchive::query()
            ->whereIn('document_archives.status_doc', array_merge($this->enAttente(), $this->rejetes()))
            ->whereHas('categorieDocument')
            ->leftJoinSub($dernierChangement, 'derniers', 'document_archives.id', '=', 'derniers.document_archive_id');
        (new VisibiliteDocumentService())->restreindre($q, $user);

        return $q;
    }

    /** Contrainte « en retard », à passer à where(). */
    public function enRetard(): Closure
    {
        $seuil = now()->subDays(self::JOURS_ATTENTE_RETARD)->toDateTimeString();
        $aujourdhui = now()->toDateString();
        $enAttente = $this->enAttente();

        return function ($q) use ($seuil, $aujourdhui, $enAttente) {
            $q->whereIn('document_archives.status_doc', $enAttente)
                ->where(function ($w) use ($seuil, $aujourdhui) {
                    $w->whereRaw(self::DEPUIS_SQL . ' <= ?', [$seuil])
                        ->orWhere(function ($e) use ($aujourdhui) {
                            $e->whereNotNull('document_archives.echeance_traitement_le')
                                ->whereDate('document_archives.echeance_traitement_le', '<', $aujourdhui);
                        });
                });
        };
    }

    /**
     * A déjà été relancé au moins une fois : journal des relances, ou — pour un
     * courrier relancé automatiquement AVANT le journal — l'ancienne date
     * rappel_courrier_envoye_le (même règle que l'onglet Courriers).
     */
    public function dejaRelance($q): void
    {
        $q->where(function ($w) {
            $w->whereNotNull('document_archives.rappel_courrier_envoye_le')
                ->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('relances_traitement')
                    ->whereColumn('relances_traitement.document_archive_id', 'document_archives.id'));
        });
    }

    public function jamaisRelance($q): void
    {
        $q->whereNull('document_archives.rappel_courrier_envoye_le')
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('relances_traitement')
                ->whereColumn('relances_traitement.document_archive_id', 'document_archives.id'));
    }

    /**
     * « Ce qui me concerne » : ce que j'ai déposé, ce où je suis taggué comme
     * personne concernée, et ce qui relève d'un service auquel j'appartiens
     * (je suis donc l'un de ceux qui peuvent le traiter).
     */
    public function concerne($q, Utilisateurs $user): void
    {
        $services = $user->serviceMetierIds();
        $q->where(function ($w) use ($user, $services) {
            $w->where('document_archives.utilisateur_id', $user->id)
                ->orWhere(fn ($t) => $this->taggueSur($t, $user))
                ->orWhereHas('categorieDocument', fn ($c) => $c->whereIn('service_metier_id', $services));
        });
    }

    /**
     * Je suis la personne concernée choisie dans la liste, ou mon prénom et mon
     * nom figurent dans la personne concernée / le destinataire saisis à la main.
     */
    public function taggueSur($q, Utilisateurs $user): void
    {
        $personnels = $user->personnels()->get(['id', 'prenom', 'nom']);
        $q->whereIn('document_archives.personnel_concerne_id', $personnels->pluck('id')->all() ?: [0]);
        // Prévenu au dépôt (« Prévenir » : personnes précises).
        $q->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('document_destinataires')
            ->whereColumn('document_destinataires.document_archive_id', 'document_archives.id')
            ->where('document_destinataires.utilisateur_id', $user->id));
        foreach ($personnels as $p) {
            if (trim((string) $p->prenom) === '' || trim((string) $p->nom) === '') {
                continue;
            }
            foreach (['nom_personne_concernee', 'destinataire_nom'] as $colonne) {
                $q->orWhere(fn ($x) => $x->where("document_archives.$colonne", 'like', '%' . addcslashes(trim($p->prenom), '%_\\') . '%')
                    ->where("document_archives.$colonne", 'like', '%' . addcslashes(trim($p->nom), '%_\\') . '%'));
            }
        }
    }

    /** Les compteurs de la page : tous, en retard, en attente, rejetés, jamais relancés, déjà relancés. */
    public function compteurs(Utilisateurs $user): array
    {
        $enAttente = $this->enAttente();

        return [
            'tous' => $this->perimetre($user)->count(),
            'retard' => $this->perimetre($user)->where($this->enRetard())->count(),
            'attente' => $this->perimetre($user)->whereIn('document_archives.status_doc', $enAttente)->count(),
            'rejetes' => $this->perimetre($user)->whereIn('document_archives.status_doc', $this->rejetes())->count(),
            'jamais' => $this->perimetre($user)->whereIn('document_archives.status_doc', $enAttente)->where(fn ($q) => $this->jamaisRelance($q))->count(),
            'relance' => $this->perimetre($user)->whereIn('document_archives.status_doc', $enAttente)->where(fn ($q) => $this->dejaRelance($q))->count(),
        ];
    }
}
