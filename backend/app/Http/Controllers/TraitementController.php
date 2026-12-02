<?php

namespace App\Http\Controllers;

use App\Models\AppelTelephonique;
use App\Models\Cheque;
use App\Models\DocumentArchive;
use App\Models\Personnels;
use App\Models\RelanceTraitement;
use App\Models\Utilisateurs;
use App\Notifications\AppelRappelNotification;
use App\Notifications\CourrierRappelNotification;
use App\Notifications\DocumentRelanceNotification;
use App\Services\DestinatairesNotification;
use App\Services\DocumentsATraiter;
use App\Services\JournalRelances;
use App\Services\VisibiliteDocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Page « À traiter » : une file unique pour ce qui attend une action — les
 * documents (liste dans DocumentController::aTraiterListe), les courriers
 * entrants en attente, les appels non traités et les chèques à enregistrer —
 * avec, pour documents, courriers et appels, la RELANCE de la bonne personne.
 *
 * Aucune règle nouvelle ici : les périmètres reprennent les compteurs de
 * l'application (courriers « En attente », appels sans traite_le, chèques sans
 * traite_le), « en retard » reprend les relances automatiques existantes
 * (courrier : deadline dépassée, ou 7 jours sans deadline ; appel : 4 h), et
 * QUI est relancé vient de config/notifications_destinataires.php — un seul
 * endroit pour savoir « qui reçoit quoi ».
 */
class TraitementController extends Controller
{
    private const PAR_PAGE = 20;

    private const HEURES_RETARD_APPEL = 4;

    private const JOURS_RETARD_COURRIER = 7;

    public function __construct(private DestinatairesNotification $destinataires, private DocumentsATraiter $documents)
    {
    }

    // ------------------------------------------------------------------ Droits

    private function interdit(Utilisateurs $u)
    {
        // Un compte dépôt (intervenant, bénéficiaire) n'a rien à traiter ici.
        return $u->estCompteDepot()
            ? response()->json(['error' => "Cette page est réservée au personnel interne."], 403)
            : null;
    }

    /** Ce que la personne voit et peut faire — une seule source, l'écran ne recalcule rien. */
    private function droits(Utilisateurs $u): array
    {
        $admin = $u->estAdministrateur();
        $a = fn (string $permission) => $admin || $u->hasPermission($permission);
        // Compte à accès limité : seules les familles dont il a la partie (voir AccesParPartie).
        $acces = app(\App\Services\AccesParPartie::class);
        $partie = fn (string $module) => $acces->aLaPartie($u, $module);

        return [
            'familles' => ['documents' => $partie('documents'), 'courriers' => $partie('documents'), 'appels' => $a('gerer_appels') && $partie('appels'), 'cheques' => $partie('cheques')],
            'relancer' => ['documents' => $a('valider_documents'), 'courriers' => $a('traiter_courrier'), 'appels' => $a('gerer_appels')],
            'traiter' => ['appels' => $a('gerer_appels'), 'cheques' => $a('gerer_cheques')],
        ];
    }

    // --------------------------------------------------------------- Compteurs

    /** Les nombres des onglets : total et en retard par famille (null si la famille est interdite). */
    public function compteurs()
    {
        $u = auth('api')->user();
        if ($refus = $this->interdit($u)) {
            return $refus;
        }
        $droits = $this->droits($u);

        $ouvertes = $droits['familles'];
        $docs = $ouvertes['documents'] ? $this->documents->compteurs($u) : null;
        $courriers = $ouvertes['courriers'] ? $this->courriers($u) : null;
        $familles = [
            'documents' => $docs ? ['total' => $docs['tous'], 'retard' => $docs['retard']] : null,
            'courriers' => $courriers ? ['total' => (clone $courriers)->count(), 'retard' => (clone $courriers)->where($this->courrierEnRetard())->count()] : null,
            'appels' => null,
            'cheques' => $ouvertes['cheques'] ? ['total' => Cheque::whereNull('traite_le')->count(), 'retard' => 0] : null,
        ];
        if ($droits['familles']['appels']) {
            $familles['appels'] = [
                'total' => AppelTelephonique::whereNull('traite_le')->count(),
                'retard' => AppelTelephonique::whereNull('traite_le')->where('created_at', '<', now()->subHours(self::HEURES_RETARD_APPEL))->count(),
            ];
        }

        return response()->json(['familles' => $familles, 'droits' => $droits], 200);
    }

    // ---------------------------------------------------------------- Courriers

    private function courriers(Utilisateurs $u)
    {
        $q = DocumentArchive::query()->where('sens_courrier', 'entrant')->where('etat_courrier', 'En attente');
        (new VisibiliteDocumentService())->restreindre($q, $u);

        return $q;
    }

    /** Même règle que la relance automatique (courriers:relancer). */
    private function courrierEnRetard(): \Closure
    {
        return function ($q) {
            $q->where('deadline_courrier', '<', now())
                ->orWhere(function ($sans) {
                    $sans->whereNull('deadline_courrier')->where('created_at', '<', now()->subDays(self::JOURS_RETARD_COURRIER));
                });
        };
    }

    private function courrierDejaRelance($q): void
    {
        $q->where(function ($w) {
            $w->whereNotNull('rappel_courrier_envoye_le')
                ->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('relances_traitement')
                    ->whereColumn('relances_traitement.document_archive_id', 'document_archives.id'));
        });
    }

    private function courrierJamaisRelance($q): void
    {
        $q->whereNull('rappel_courrier_envoye_le')
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('relances_traitement')
                ->whereColumn('relances_traitement.document_archive_id', 'document_archives.id'));
    }

    public function courriersListe(Request $request)
    {
        $u = auth('api')->user();
        if ($refus = $this->interdit($u)) {
            return $refus;
        }
        if (!$this->droits($u)['familles']['courriers']) {
            return response()->json(['error' => "Cette partie de l'application ne vous est pas ouverte."], 403);
        }
        $v = $request->validate([
            'filtre' => 'nullable|in:tous,retard,jamais,relance',
            'q' => 'nullable|string|max:120',
            'mien' => 'nullable|boolean',
            'tri' => 'nullable|in:h,objet,adresse,ech,auteur',
            'sens' => 'nullable|in:asc,desc',
            'page' => 'nullable|integer|min:1',
        ]);

        $base = $this->courriers($u);
        $compteurs = [
            'tous' => (clone $base)->count(),
            'retard' => (clone $base)->where($this->courrierEnRetard())->count(),
            'jamais' => (clone $base)->where(fn ($q) => $this->courrierJamaisRelance($q))->count(),
            'relance' => (clone $base)->where(fn ($q) => $this->courrierDejaRelance($q))->count(),
        ];

        $liste = clone $base;
        match ($v['filtre'] ?? 'tous') {
            'retard' => $liste->where($this->courrierEnRetard()),
            'jamais' => $liste->where(fn ($q) => $this->courrierJamaisRelance($q)),
            'relance' => $liste->where(fn ($q) => $this->courrierDejaRelance($q)),
            default => null,
        };
        if (!empty($v['mien'])) {
            // Adressé à moi (le nom saisi à la main contient mon prénom et mon nom) ou enregistré par moi.
            $noms = $this->nomsDe($u);
            $liste->where(function ($w) use ($u, $noms) {
                $w->where('utilisateur_id', $u->id);
                foreach ($noms as [$prenom, $nom]) {
                    $w->orWhere(fn ($x) => $x->where('destinataire_nom', 'like', '%' . addcslashes($prenom, '%_\\') . '%')
                        ->where('destinataire_nom', 'like', '%' . addcslashes($nom, '%_\\') . '%'));
                }
            });
        }
        foreach (preg_split('/\s+/', trim((string) ($v['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $mot) {
            $like = '%' . addcslashes($mot, '%_\\') . '%';
            $liste->where(function ($w) use ($like) {
                foreach (['objet', 'titre_document', 'expediteur_nom', 'destinataire_nom', 'code_reference', 'auteur'] as $colonne) {
                    $w->orWhere($colonne, 'like', $like);
                }
            });
        }

        $tri = $v['tri'] ?? 'h';
        $sens = $v['sens'] ?? ($tri === 'h' ? 'desc' : 'asc');
        $dir = $sens === 'asc' ? 'asc' : 'desc';
        match ($tri) {
            // « Reçu depuis » : le plus ancien (date la plus petite) attend le plus longtemps.
            'h' => $liste->orderBy('created_at', $dir === 'desc' ? 'asc' : 'desc'),
            'objet' => $liste->orderBy('objet', $dir),
            'adresse' => $liste->orderBy('destinataire_nom', $dir),
            'auteur' => $liste->orderBy('auteur', $dir),
            'ech' => $liste->orderByRaw('(deadline_courrier IS NULL) asc')->orderBy('deadline_courrier', $dir),
        };

        $page = $liste->orderBy('id')->paginate(self::PAR_PAGE, ['*'], 'page', (int) ($v['page'] ?? 1));
        $relances = JournalRelances::pour('courrier', $page->getCollection());

        $elements = $page->getCollection()->map(function (DocumentArchive $d) use ($relances) {
            $deadline = $d->deadline_courrier;
            $enRetard = $deadline
                ? $deadline->copy()->startOfDay()->lte(now())
                : $d->created_at->lte(now()->subDays(self::JOURS_RETARD_COURRIER));

            return [
                'id' => $d->id,
                'famille' => 'courriers',
                'reference' => $d->code_reference,
                'objet' => $d->objet ?: $d->titre_document,
                'expediteur' => $d->expediteur_nom,
                'adresse_a' => $d->destinataire_nom,
                'auteur' => $d->auteur,
                'extension' => pathinfo($d->chemin_stockage_serveur ?? $d->nom_fichier_original ?? '', PATHINFO_EXTENSION),
                'recu' => $d->created_at->toIso8601String(),
                'heures' => max(0, (int) $d->created_at->diffInHours(now())),
                'echeance' => $deadline?->toDateString(),
                'en_retard' => (bool) $enRetard,
                'relances' => $relances[$d->id] ?? [],
            ];
        });

        return response()->json($this->enveloppe($page, $elements, $compteurs), 200);
    }

    // ------------------------------------------------------------------- Appels

    public function appelsListe(Request $request)
    {
        $u = auth('api')->user();
        if ($refus = $this->interdit($u)) {
            return $refus;
        }
        if (!$this->droits($u)['familles']['appels']) {
            return response()->json(['error' => "Cette partie de l'application ne vous est pas ouverte."], 403);
        }
        $v = $request->validate([
            'filtre' => 'nullable|in:tous,retard,jamais,relance',
            'q' => 'nullable|string|max:120',
            'mien' => 'nullable|boolean',
            'tri' => 'nullable|in:h,nom,objet',
            'sens' => 'nullable|in:asc,desc',
            'page' => 'nullable|integer|min:1',
        ]);

        $appels = AppelTelephonique::with(['utilisateur.personnels', 'serviceMetierConcerne', 'personnelConcerne'])
            ->whereNull('traite_le')->get();
        $relances = JournalRelances::pour('appel', $appels);
        $seuil = now()->subHours(self::HEURES_RETARD_APPEL);
        $enRetard = fn (AppelTelephonique $a) => $a->created_at->lt($seuil);

        $compteurs = [
            'tous' => $appels->count(),
            'retard' => $appels->filter($enRetard)->count(),
            'jamais' => $appels->filter(fn ($a) => empty($relances[$a->id]))->count(),
            'relance' => $appels->filter(fn ($a) => !empty($relances[$a->id]))->count(),
        ];

        $liste = $appels->filter(function (AppelTelephonique $a) use ($v, $enRetard, $relances) {
            return match ($v['filtre'] ?? 'tous') {
                'retard' => $enRetard($a),
                'jamais' => empty($relances[$a->id]),
                'relance' => !empty($relances[$a->id]),
                default => true,
            };
        });
        if (!empty($v['mien'])) {
            $controleur = app(AppelTelephoniqueController::class);
            $liste = $liste->filter(fn (AppelTelephonique $a) => $a->utilisateur_id === $u->id
                || $controleur->utilisateursConcernesIds($a)->contains($u->id));
        }
        $mots = array_map([$this, 'normaliser'], preg_split('/\s+/', trim((string) ($v['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY));
        if ($mots) {
            $liste = $liste->filter(function (AppelTelephonique $a) use ($mots) {
                $texte = $this->normaliser(implode(' ', [$a->appelant_nom, $a->appelant_organisation, $a->appelant_telephone, $a->objet, $a->message, $a->oriente_nom, $a->personne_concernee_texte]));
                foreach ($mots as $mot) {
                    if (!str_contains($texte, $mot)) {
                        return false;
                    }
                }

                return true;
            });
        }

        $tri = $v['tri'] ?? 'h';
        $sens = $v['sens'] ?? ($tri === 'h' ? 'desc' : 'asc');
        $liste = $liste->sortBy(
            fn (AppelTelephonique $a) => $tri === 'h' ? $a->created_at->getTimestamp() : $this->normaliser((string) ($tri === 'nom' ? $a->appelant_nom : $a->objet)),
            SORT_REGULAR,
            // « Reçu depuis » : le plus ancien attend le plus longtemps.
            $tri === 'h' ? $sens === 'asc' : $sens === 'desc',
        )->values();

        $total = $liste->count();
        $pageCourante = max(1, (int) ($v['page'] ?? 1));
        $tranche = $liste->forPage($pageCourante, self::PAR_PAGE)->values();

        $idsPersonnels = $tranche->pluck('personnels_concernes_ids')->filter()->flatten()->unique();
        $personnels = Personnels::whereIn('id', $idsPersonnels)->get()->keyBy('id');

        $elements = $tranche->map(function (AppelTelephonique $a) use ($personnels, $relances, $enRetard) {
            $pour = collect($a->personnels_concernes_ids ?? [])
                ->map(fn ($id) => $personnels->get($id))->filter()
                ->map(fn ($p) => trim("{$p->prenom} {$p->nom}"));
            if ($pour->isEmpty() && $a->personnelConcerne) {
                $pour->push(trim("{$a->personnelConcerne->prenom} {$a->personnelConcerne->nom}"));
            }
            if ($a->serviceMetierConcerne) {
                $pour->push($a->serviceMetierConcerne->nom_service);
            }
            if ($a->groupe_concerne) {
                $pour->push($a->groupe_concerne === AppelTelephonique::GROUPE_RESPONSABLES_SECTEUR ? 'Responsables de secteur' : $a->groupe_concerne);
            }
            if ($a->personne_concernee_texte) {
                $pour->push($a->personne_concernee_texte);
            }

            return [
                'id' => $a->id,
                'famille' => 'appels',
                'nom' => $a->appelant_nom,
                'organisation' => $a->appelant_organisation,
                'telephone' => $a->appelant_telephone,
                'objet' => $a->objet,
                'message' => $a->message,
                'pour' => $pour->filter()->unique()->values()->all(),
                'oriente' => trim(implode(' · ', array_filter([$a->oriente_nom, $a->oriente_service]))) ?: null,
                'auteur' => JournalRelances::nomDe($a->utilisateur),
                'recu' => $a->created_at->toIso8601String(),
                'heures' => max(0, (int) $a->created_at->diffInHours(now())),
                'en_retard' => $enRetard($a),
                'relances' => $relances[$a->id] ?? [],
            ];
        });

        return response()->json([
            'elements' => $elements,
            'page' => $pageCourante,
            'pages' => max(1, (int) ceil($total / self::PAR_PAGE)),
            'total_resultats' => $total,
            'par_page' => self::PAR_PAGE,
            'compteurs' => $compteurs,
        ], 200);
    }

    // ------------------------------------------------------------------ Chèques

    public function cheques(Request $request)
    {
        $u = auth('api')->user();
        if ($refus = $this->interdit($u)) {
            return $refus;
        }
        if (!$this->droits($u)['familles']['cheques']) {
            return response()->json(['error' => "Cette partie de l'application ne vous est pas ouverte."], 403);
        }
        $v = $request->validate([
            'q' => 'nullable|string|max:120',
            'mien' => 'nullable|boolean',
            'tri' => 'nullable|in:h,emetteur,montant',
            'sens' => 'nullable|in:asc,desc',
            'page' => 'nullable|integer|min:1',
        ]);

        $total = Cheque::whereNull('traite_le')->count();
        $liste = Cheque::with('utilisateur.personnels')->whereNull('traite_le');
        if (!empty($v['mien'])) {
            $liste->where('utilisateur_id', $u->id);
        }
        foreach (preg_split('/\s+/', trim((string) ($v['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $mot) {
            $like = '%' . addcslashes($mot, '%_\\') . '%';
            $liste->where(function ($w) use ($like) {
                foreach (['nom_emetteur', 'nom_beneficiaire', 'banque_emettrice', 'numero_cheque', 'numero_bordereau_remise'] as $colonne) {
                    $w->orWhere($colonne, 'like', $like);
                }
            });
        }

        $tri = $v['tri'] ?? 'h';
        $sens = $v['sens'] ?? ($tri === 'h' || $tri === 'montant' ? 'desc' : 'asc');
        $dir = $sens === 'asc' ? 'asc' : 'desc';
        match ($tri) {
            'h' => $liste->orderBy('created_at', $dir === 'desc' ? 'asc' : 'desc'),
            'emetteur' => $liste->orderBy('nom_emetteur', $dir),
            'montant' => $liste->orderBy('montant', $dir),
        };

        $page = $liste->orderBy('id')->paginate(self::PAR_PAGE, ['*'], 'page', (int) ($v['page'] ?? 1));
        $elements = $page->getCollection()->map(fn (Cheque $c) => [
            'id' => $c->id,
            'famille' => 'cheques',
            'emetteur' => $c->nom_emetteur,
            'beneficiaire' => $c->nom_beneficiaire,
            'numero' => $c->numero_cheque,
            'banque' => $c->banque_emettrice,
            'bordereau' => $c->numero_bordereau_remise,
            'montant' => $c->montant !== null ? (float) $c->montant : null,
            'date_emission' => $c->date_emission?->toDateString(),
            'date_depot' => $c->date_depot?->toDateString(),
            'auteur' => JournalRelances::nomDe($c->utilisateur),
            'recu' => $c->created_at->toIso8601String(),
            'heures' => max(0, (int) $c->created_at->diffInHours(now())),
            'en_retard' => false,
            'relances' => [],
        ]);

        return response()->json($this->enveloppe($page, $elements, ['tous' => $total, 'retard' => 0, 'jamais' => 0, 'relance' => 0]), 200);
    }

    // ------------------------------------------------------------------ Relance

    /**
     * Retrouve l'objet à relancer et tout ce qu'il faut pour le faire : règle
     * de destinataires, contexte, notification. Rend un tableau, ou une
     * réponse d'erreur (introuvable, pas le droit, plus en attente).
     */
    private function cible(string $type, int $id, Utilisateurs $u, ?string $message = null)
    {
        $droits = $this->droits($u)['relancer'];
        $par = JournalRelances::nomDe($u);
        $refus = fn (string $texte, int $code) => response()->json(['error' => $texte], $code);

        if ($type === 'appel') {
            $appel = AppelTelephonique::find($id);
            if (!$appel) {
                return $refus("Cet appel n'existe plus.", 404);
            }
            if (!$droits['appels']) {
                return $refus("Vous n'êtes pas habilité à relancer un appel.", 403);
            }
            if ($appel->traite_le) {
                return $refus('Cet appel est déjà traité.', 422);
            }

            return [
                'objet' => $appel, 'regle' => 'appel_rappel', 'contexte' => $this->destinataires->contexteAppel($appel),
                'fabrique' => fn () => new AppelRappelNotification($appel, $message, $par),
            ];
        }

        $document = DocumentArchive::find($id);
        if (!$document) {
            return $refus("Ce document n'existe plus.", 404);
        }
        if (!(new VisibiliteDocumentService())->estVisiblePar($document, $u)) {
            return $refus("Vous n'avez pas accès à ce document.", 403);
        }

        if ($type === 'courrier') {
            if (!$droits['courriers']) {
                return $refus('Seuls les administrateurs et le personnel Comptabilité/Paie peuvent relancer un courrier.', 403);
            }
            if ($document->sens_courrier !== 'entrant' || $document->etat_courrier !== 'En attente') {
                return $refus("Ce courrier n'est plus en attente.", 422);
            }
            $deadlineDepassee = (bool) ($document->deadline_courrier && $document->deadline_courrier->isPast());

            return [
                'objet' => $document, 'regle' => 'courrier', 'contexte' => $this->destinataires->contexteCourrier($document),
                'fabrique' => fn () => new CourrierRappelNotification($document, $deadlineDepassee, $message, $par),
            ];
        }

        if (!$droits['documents']) {
            return $refus("Vous n'êtes pas habilité à relancer la validation d'un document.", 403);
        }
        $statut = $document->status_doc instanceof \BackedEnum ? $document->status_doc->value : $document->status_doc;
        if (!in_array($statut, $this->documents->enAttente(), true)) {
            return $refus("Ce document n'attend plus de validation.", 422);
        }

        return [
            'objet' => $document, 'regle' => 'document_relance', 'contexte' => $this->destinataires->contexteDocument($document),
            'fabrique' => fn () => new DocumentRelanceNotification($document, $par, $message),
        ];
    }

    /** À qui partirait la relance : un groupe par public de la règle, avec leur nombre et quelques noms. */
    public function destinataires(Request $request)
    {
        $u = auth('api')->user();
        if ($refus = $this->interdit($u)) {
            return $refus;
        }
        $v = $request->validate(['type' => 'required|in:courrier,appel,document', 'id' => 'required|integer']);

        $cible = $this->cible($v['type'], (int) $v['id'], $u);
        if ($cible instanceof \Illuminate\Http\JsonResponse) {
            return $cible;
        }

        return response()->json([
            'groupes' => $this->destinataires->apercu($cible['regle'], $cible['contexte'], [$u->id]),
        ], 200);
    }

    /**
     * Envoie la relance. `publics` : les groupes choisis (cases de la fenêtre) ;
     * vide = tous ceux que la règle prévoit (relance groupée). Celui qui
     * relance ne se relance pas lui-même. Chaque relance est journalisée.
     */
    public function relancer(Request $request)
    {
        $u = auth('api')->user();
        if ($refus = $this->interdit($u)) {
            return $refus;
        }
        $v = $request->validate([
            'type' => 'required|in:courrier,appel,document',
            'id' => 'required|integer',
            'publics' => 'nullable|array',
            'publics.*' => 'string|in:' . implode(',', array_keys(DestinatairesNotification::PUBLICS)),
            'message' => 'nullable|string|max:500',
        ]);
        $message = isset($v['message']) && trim($v['message']) !== '' ? trim($v['message']) : null;

        $cible = $this->cible($v['type'], (int) $v['id'], $u, $message);
        if ($cible instanceof \Illuminate\Http\JsonResponse) {
            return $cible;
        }

        $publicsRegle = $this->destinataires->regle($cible['regle'])['publics'];
        $choisis = array_values(array_intersect($publicsRegle, $v['publics'] ?? []));
        if (!empty($v['publics']) && empty($choisis)) {
            return response()->json(['error' => 'Choisissez au moins un destinataire.'], 422);
        }

        $nombre = $this->destinataires->envoyer($cible['regle'], $cible['contexte'], $cible['fabrique'], [$u->id], $choisis);
        if ($nombre === 0) {
            return response()->json(['error' => 'Personne à relancer : aucun destinataire pour ce choix.'], 422);
        }

        $relance = JournalRelances::enregistrer($cible['objet'], RelanceTraitement::MODE_MANUELLE, $u->id, $nombre, $choisis ?: $publicsRegle, $message);

        return response()->json([
            'message' => 'Relance envoyée',
            'destinataires' => $nombre,
            'relance' => [
                'mode' => RelanceTraitement::MODE_MANUELLE,
                'par' => JournalRelances::nomDe($u),
                'le' => $relance->created_at->toIso8601String(),
                'destinataires' => $nombre,
                'message' => $relance->message,
            ],
        ], 200);
    }

    // ------------------------------------------------------------------ Outils

    private function enveloppe($page, Collection $elements, array $compteurs): array
    {
        return [
            'elements' => $elements,
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'total_resultats' => $page->total(),
            'par_page' => $page->perPage(),
            'compteurs' => $compteurs,
        ];
    }

    /** [[prénom, nom], ...] des fiches du personnel de cet utilisateur. */
    private function nomsDe(Utilisateurs $u): array
    {
        return $u->personnels()->get(['prenom', 'nom'])
            ->filter(fn ($p) => trim((string) $p->prenom) !== '' && trim((string) $p->nom) !== '')
            ->map(fn ($p) => [trim($p->prenom), trim($p->nom)])->values()->all();
    }

    /** Minuscules sans accents, pour chercher sans se soucier de la saisie. */
    private function normaliser(?string $texte): string
    {
        return mb_strtolower(\App\Services\TelephonieAlertes::sansAccents($texte));
    }
}
