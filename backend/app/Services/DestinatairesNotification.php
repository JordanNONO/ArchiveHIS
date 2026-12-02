<?php

namespace App\Services;

use App\Http\Controllers\AppelTelephoniqueController;
use App\Models\AppelTelephonique;
use App\Models\DocumentArchive;
use App\Models\Personnels;
use App\Models\ServiceMetier;
use App\Models\Utilisateurs;
use Closure;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * Point de passage UNIQUE pour savoir « qui reçoit quoi ». Les règles sont
 * dans config/notifications_destinataires.php (une ligne par type) ; ici on
 * ne fait que résoudre les six publics en comptes Utilisateurs, dédoublonner
 * et envoyer.
 *
 * Chaque appelant fournit un « contexte » : pour chaque public qui dépend de
 * l'objet (concernés, auteur, service, valideurs), la liste des ids — ou une
 * fonction qui la calcule, appelée seulement si la règle en a besoin. Les
 * publics « admins » et « equipe_appels » se résolvent tout seuls.
 */
class DestinatairesNotification
{
    public const PUBLICS = [
        'concernes' => 'Concernés',
        'auteur' => 'Auteur',
        'service' => 'Service',
        'valideurs' => 'Valideurs',
        'admins' => 'Admins',
        'equipe_appels' => 'Équipe appels',
    ];

    public function regle(string $type): array
    {
        $regle = config("notifications_destinataires.{$type}");
        if (!$regle) {
            throw new \InvalidArgumentException("Aucune règle de destinataires pour le type « {$type} » (voir config/notifications_destinataires.php).");
        }

        return $regle + ['publics' => [], 'secours' => []];
    }

    /**
     * Destinataires d'un type de notification : collection de
     * ['utilisateur' => Utilisateurs, 'public' => le premier public de la
     * règle qui l'a désigné]. Chaque compte n'apparaît qu'une fois.
     */
    public function resoudre(string $type, array $contexte, array $exclusIds = [], array $publicsAutorises = []): Collection
    {
        $regle = $this->regle($type);
        // Relance à la main : la personne a choisi à qui l'envoyer parmi les
        // groupes de la règle. Jamais un groupe que la règle ne prévoit pas, et
        // pas de repli sur « secours » : elle a choisi, on ne prévient personne
        // d'autre.
        if (!empty($publicsAutorises)) {
            $regle['publics'] = array_values(array_intersect($regle['publics'], $publicsAutorises));
            $regle['secours'] = [];
        }
        $exclus = collect($exclusIds)->filter()->map(fn ($id) => (int) $id);

        $parPublic = $this->idsParPublic($regle['publics'], $contexte, $exclus);
        if ($parPublic->flatten()->isEmpty() && !empty($regle['secours'])) {
            $parPublic = $this->idsParPublic($regle['secours'], $contexte, $exclus);
        }

        // Premier public gagnant : « concerné » prime sur « équipe appels »,
        // dans l'ordre où la règle les liste.
        $publicDe = [];
        foreach ($parPublic as $public => $ids) {
            foreach ($ids as $id) {
                $publicDe[$id] ??= $public;
            }
        }
        if (empty($publicDe)) {
            return collect();
        }

        return Utilisateurs::whereIn('id', array_keys($publicDe))->get()
            ->map(fn (Utilisateurs $u) => ['utilisateur' => $u, 'public' => $publicDe[$u->id]])
            ->values();
    }

    /**
     * Résout puis envoie. `$fabrique(Utilisateurs $u, string $public)` rend
     * la notification à envoyer à ce destinataire (le public permet d'adapter
     * le texte, ex. « Un appel pour vous » pour un concerné). Rend le nombre
     * de destinataires.
     */
    public function envoyer(string $type, array $contexte, Closure $fabrique, array $exclusIds = [], array $publicsAutorises = []): int
    {
        $destinataires = $this->resoudre($type, $contexte, $exclusIds, $publicsAutorises);
        foreach ($destinataires as $d) {
            /** @var Notification $notification */
            $notification = $fabrique($d['utilisateur'], $d['public']);
            $d['utilisateur']->notify($notification);
        }

        return $destinataires->count();
    }

    /**
     * Les groupes de personnes qui recevraient une relance de ce type, avec
     * leur nombre et quelques noms — pour que « Relancer » dise À QUI avant
     * d'envoyer (case par groupe). Même règle que l'envoi : un groupe vide
     * n'est pas proposé.
     *
     * @return array<int, array{public: string, libelle: string, nombre: int, noms: string[]}>
     */
    public function apercu(string $type, array $contexte, array $exclusIds = []): array
    {
        $regle = $this->regle($type);
        $exclus = collect($exclusIds)->filter()->map(fn ($id) => (int) $id);
        $parPublic = $this->idsParPublic($regle['publics'], $contexte, $exclus);

        $groupes = [];
        foreach ($parPublic as $public => $ids) {
            if ($ids->isEmpty()) {
                continue;
            }
            $noms = Utilisateurs::with('personnels:id,utilisateur_id,nom,prenom')->whereIn('id', $ids)->get()
                ->map(fn (Utilisateurs $u) => JournalRelances::nomDe($u))->filter()->sort()->values();
            $groupes[] = [
                'public' => $public,
                'libelle' => self::PUBLICS[$public] ?? $public,
                'nombre' => $ids->count(),
                'noms' => $noms->take(6)->all(),
            ];
        }

        return $groupes;
    }

    /**
     * Publics qui désignent l'équipe interne : un compte dépôt (intervenant,
     * bénéficiaire) n'en fait jamais partie, même si un rôle mal paramétré
     * l'y rattachait — ces notifications portent des informations internes.
     * « auteur » et « concernes » restent ouverts : ils visent la personne
     * elle-même (ex. le suivi de son propre dépôt).
     */
    private const PUBLICS_INTERNES = ['service', 'valideurs', 'admins', 'equipe_appels'];

    private function idsParPublic(array $publics, array $contexte, Collection $exclus): Collection
    {
        $comptesDepot = null;

        return collect($publics)->mapWithKeys(function (string $public) use ($contexte, $exclus, &$comptesDepot) {
            $ids = match ($public) {
                'admins' => $this->idsAdmins(),
                'equipe_appels' => Utilisateurs::whereHas('roles.permissions', fn ($q) => $q->where('code_perm', 'gerer_appels'))->pluck('id'),
                default => $this->depuisContexte($contexte[$public] ?? null),
            };
            $ids = collect($ids)->filter()->map(fn ($id) => (int) $id)->unique()->diff($exclus);

            if (in_array($public, self::PUBLICS_INTERNES, true) && $ids->isNotEmpty()) {
                $comptesDepot ??= Utilisateurs::whereHas('roles', fn ($q) => $q->whereIn('nom', Utilisateurs::ROLES_COMPTE_DEPOT))
                    ->pluck('id')->map(fn ($id) => (int) $id);
                $ids = $ids->diff($comptesDepot);
            }

            return [$public => $ids->values()];
        });
    }

    private function depuisContexte($valeur): iterable
    {
        if ($valeur instanceof Closure) {
            $valeur = $valeur();
        }
        if ($valeur instanceof Collection && $valeur->first() instanceof Utilisateurs) {
            return $valeur->pluck('id');
        }

        return $valeur ?? [];
    }

    // ---------------------------------------------------------------------
    // Contextes prêts à l'emploi
    // ---------------------------------------------------------------------

    public function contexteAppel(AppelTelephonique $appel): array
    {
        return [
            'concernes' => fn () => app(AppelTelephoniqueController::class)->utilisateursConcernesIds($appel),
            'auteur' => [$appel->utilisateur_id],
        ];
    }

    /**
     * Les comptes « taggués » sur un document ou un courrier : la personne
     * concernée choisie dans la liste, ou saisie à la main (personne concernée,
     * destinataire d'un courrier) quand son prénom et son nom y figurent.
     */
    public function idsConcernesDocument(DocumentArchive $document): Collection
    {
        $ids = $document->destinataires()->pluck('utilisateurs.id');
        if ($document->personnel_concerne_id) {
            $ids->push(Personnels::where('id', $document->personnel_concerne_id)->value('utilisateur_id'));
        }
        $textes = array_filter([$document->nom_personne_concernee, $document->destinataire_nom], fn ($t) => trim((string) $t) !== '');
        if ($textes) {
            $texte = ' ' . mb_strtolower(TelephonieAlertes::sansAccents(implode(' ', $textes))) . ' ';
            foreach (Personnels::whereNotNull('utilisateur_id')->get(['utilisateur_id', 'prenom', 'nom']) as $p) {
                $prenom = mb_strtolower(TelephonieAlertes::sansAccents($p->prenom));
                $nom = mb_strtolower(TelephonieAlertes::sansAccents($p->nom));
                if ($prenom !== '' && $nom !== '' && str_contains($texte, $prenom) && str_contains($texte, $nom)) {
                    $ids->push($p->utilisateur_id);
                }
            }
        }

        return $ids->filter()->unique()->values();
    }

    public function contexteDocument(DocumentArchive $document): array
    {
        return [
            'concernes' => fn () => $this->idsConcernesDocument($document),
            'auteur' => [$document->utilisateur_id],
            'valideurs' => fn () => app(DocumentStatusService::class)->validateursDuService($document)->pluck('id'),
            'service' => fn () => $this->idsMembresService($document->categorieDocument?->service_metier_id),
        ];
    }

    /** Courriers : gérés au quotidien par le service Administratif. */
    public function contexteCourrier(DocumentArchive $document): array
    {
        return [
            'concernes' => fn () => $this->idsConcernesDocument($document),
            'auteur' => [$document->utilisateur_id],
            'service' => fn () => $this->idsMembresService(ServiceMetier::where('code_service', 'ADMINISTRATIF')->value('id')),
        ];
    }

    public function idsAdmins(): Collection
    {
        return Utilisateurs::whereHas('roles', fn ($q) => $q->whereIn('nom', ['Administrator', 'Super Administrateur']))->pluck('id');
    }

    public function idsMembresService(?int $serviceMetierId): Collection
    {
        if (!$serviceMetierId) {
            return collect();
        }

        return Utilisateurs::whereHas('roles', fn ($q) => $q->where('service_metier_id', $serviceMetierId))->pluck('id');
    }
}
