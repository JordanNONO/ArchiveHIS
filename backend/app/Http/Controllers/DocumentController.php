<?php

namespace App\Http\Controllers;

use App\Enums\StatutDocument;
use App\Events\DocumentModifie;
use App\Events\DocumentStatutMisAJour;
use App\Events\DocumentSupprime;
use App\Mail\CongeDecisionMail;
use App\Mail\DocumentSharedExternalMail;
use App\Mail\DocumentSharedMail;
use App\Models\CategorieDocument;
use App\Models\CourrierCompteur;
use App\Models\Consultation;
use App\Models\DocumentArchive;
use App\Models\DocumentPieceJointe;
use App\Models\DocumentVersion;
use App\Jobs\AnalyserDocumentIA;
use App\Models\HistoriqueStatut;
use App\Models\Personnels;
use App\Models\AppelTelephonique;
use App\Models\PaiDossier;
use App\Models\PaiObjectif;
use App\Models\Share;
use App\Models\ServiceMetier;
use App\Models\TypeDocument;
use App\Models\Utilisateurs;
use App\Notifications\DocumentSharedNotification;
use App\Notifications\CourrierRappelNotification;
use App\Services\DocumentAnalysisIAService;
use App\Services\GeminiFallbackService;
use App\Services\OcrFallbackService;
use App\Services\DocumentStatusService;
use App\Services\OnlyOfficeConversionService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class DocumentController extends Controller
{
    public function index()
    {
        $user = auth('api')->user();
        $query = DocumentArchive::with('utilisateur.roles', 'categorieDocument', 'typeDocument', 'personnelConcerne', 'suiviDelaiActif.etapeWorkflow')
            // Juste le NOMBRE de pièces jointes : c'est tout ce qu'il faut
            // pour afficher le trombone dans un registre (voir Courriers.jsx).
            // Charger les pièces elles-mêmes alourdirait une réponse qui
            // contient déjà tous les documents visibles, pour une information
            // qu'on ne consulte qu'une ligne à la fois.
            ->withCount('piecesJointes')
            ->withExists(['favorites as is_favorite' => function ($q) use ($user) {
                $q->where('utilisateur_id', $user->id);
            }]);
        $this->restreindreParVisibilite($query, $user);

        return response()->json($query->orderBy('titre_document')->get(), 200);
    }

    /**
     * Recherche plein texte côté serveur — jusqu'ici toute la recherche se
     * faisait côté navigateur sur la liste déjà chargée (voir recherche.js),
     * sans passer par un index (texte_extrait n'était jamais interrogé côté
     * SQL). Mêmes règles de visibilité que index() : ne jamais renvoyer un
     * document que l'utilisateur ne devrait pas voir juste parce qu'il
     * matche la requête.
     */
    public function recherche(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json([], 200);
        }

        $user = auth('api')->user();
        $query = DocumentArchive::with('utilisateur.roles', 'categorieDocument', 'typeDocument', 'personnelConcerne', 'suiviDelaiActif.etapeWorkflow')
            ->withExists(['favorites as is_favorite' => function ($fav) use ($user) {
                $fav->where('utilisateur_id', $user->id);
            }]);

        // Mode "boolean" avec chaque mot obligatoire (+mot*) plutôt que le mode
        // par défaut ("natural language", qui classe par pertinence mais
        // n'exige qu'un SEUL mot en commun) : une recherche à plusieurs mots
        // doit exiger TOUS les mots pour rester précise ("le document que je
        // cherche", pas une liste de vaguement apparentés). Le '*' final
        // permet de matcher un mot encore incomplet (ex: "rappor" → "rapport"),
        // comme une recherche façon explorateur de fichiers.
        //
        // InnoDB ignore par défaut les mots de moins de 3 caractères dans un
        // index FULLTEXT (innodb_ft_min_token_size, réglage serveur global) —
        // "RH" ne remonterait donc jamais rien en MATCH AGAINST. On bascule
        // sur un LIKE pour les requêtes courtes (ou si, après nettoyage, aucun
        // mot n'atteint 3 caractères) plutôt que de dépendre d'une
        // configuration MySQL à changer sur le serveur de production.
        $mots = preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY);
        $motsIndexables = [];
        foreach ($mots as $mot) {
            // Nettoie les opérateurs spéciaux du mode boolean (+-<>~*"()) pour
            // qu'un mot de recherche contenant l'un de ces caractères ne casse
            // jamais la syntaxe de la requête MATCH AGAINST.
            $motNettoye = preg_replace('/[+\-<>~*"()]/', '', $mot);
            if (mb_strlen($motNettoye) >= 3) {
                $motsIndexables[] = $motNettoye;
            }
        }

        if (mb_strlen($q) < 4 || empty($motsIndexables)) {
            $query->where('texte_recherche', 'like', '%' . $q . '%');
        } else {
            $requeteBooleenne = implode(' ', array_map(fn ($m) => '+' . $m . '*', $motsIndexables));
            $query->whereFullText('texte_recherche', $requeteBooleenne, ['mode' => 'boolean']);
        }

        $this->restreindreParVisibilite($query, $user);

        // Précision (quels documents) et classement (dans quel ordre) sont deux
        // choses différentes — whereFullText() ci-dessus ne trie pas par
        // pertinence en mode boolean. Un document dont le TITRE contient la
        // requête est presque toujours celui que l'utilisateur cherche
        // vraiment (comme un explorateur de fichiers qui priorise le nom) :
        // remonté en premier, avant le classement par pertinence du contenu
        // (score MATCH AGAINST en mode natural language, calculé ici
        // uniquement pour le tri — le filtrage strict reste géré au-dessus).
        // code_reference en plus de titre_document dans ce départage prioritaire
        // (retour utilisateur : chercher une référence de courrier/colis exacte
        // pouvait faire remonter un autre document du même mois en premier,
        // le titre d'un courrier ne contenant jamais sa référence — voir
        // CourrierForm.jsx, titre = "Courrier entrant — {objet}"). Sans ce
        // départage, deux références très proches (CRE-261012/CRE-261086)
        // dépendaient d'un score de pertinence MATCH AGAINST qui peut les
        // départager dans le mauvais sens.
        return response()->json(
            $query->orderByRaw('CASE WHEN titre_document LIKE ? OR code_reference LIKE ? THEN 0 ELSE 1 END', ['%' . $q . '%', '%' . $q . '%'])
                ->orderByRaw('MATCH(texte_recherche) AGAINST(?) DESC', [$q])
                ->get(),
            200
        );
    }

    /**
     * Délègue à VisibiliteDocumentService (partagée avec CategorieController,
     * TypeDocumentController et GenererZipDossier) — signature inchangée pour
     * ne toucher aucun des nombreux appels existants dans ce contrôleur.
     */
    private function restreindreParVisibilite($query, Utilisateurs $user): void
    {
        (new \App\Services\VisibiliteDocumentService())->restreindre($query, $user);
    }

    /**
     * Idem, voir VisibiliteDocumentService::estVisiblePar().
     */
    private function documentEstVisiblePar(DocumentArchive $document, Utilisateurs $user): bool
    {
        return (new \App\Services\VisibiliteDocumentService())->estVisiblePar($document, $user);
    }

    /**
     * Déclenche l'extraction IA en tâche de fond quand elle n'a pas déjà eu
     * lieu au dépôt (bouton "Analyser avec l'IA", voir AnalyserIaBouton.jsx —
     * n'existe que sur l'archivage manuel interne). Couvre ainsi TOUS les
     * autres points d'entrée sans rien changer à leur formulaire : espace de
     * dépôt externe, réclamation/signalement/congé/paie, et tout nouveau
     * contenu de fichier (nouvelle version, édition Word) — texte_extrait
     * reste à jour partout pour la recherche plein texte (recherche()).
     * PDF/image analysés directement ; le reste des formats bureautiques
     * acceptés à l'archivage (Word/Excel/PowerPoint...) passe d'abord par une
     * conversion PDF via OnlyOffice — voir AnalyserDocumentIA::handle() et
     * OnlyOfficeConversionService. Échec silencieux déjà géré dans le job.
     */
    private function lancerAnalyseIaSiNecessaire(DocumentArchive $document): void
    {
        if (!empty($document->texte_extrait)) {
            return;
        }
        $mime = $document->format_mime ?? '';
        if ($mime === 'application/pdf' || str_starts_with($mime, 'image/')) {
            AnalyserDocumentIA::dispatch($document);
            return;
        }
        $extension = strtolower(pathinfo($document->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION));
        if (OnlyOfficeConversionService::estConvertible($extension)) {
            AnalyserDocumentIA::dispatch($document);
        }
    }

    /**
     * Peut renommer/déplacer/supprimer (corbeille, restauration, purge
     * définitive) CE document précis — jusqu'ici seule la VISIBILITÉ
     * (documentEstVisiblePar) protégeait ces actions dans destroy()/update()/
     * restore()/forceDestroy(), pas un vrai droit. Corrige volontairement
     * seulement les deux cas sans ambiguïté :
     * - Viewer (documenté "ne dispose d'aucune permission de modification",
     *   voir Utilisateurs::estViewer()) ne doit RIEN pouvoir supprimer/renommer,
     *   alors qu'il voit tout comme un administrateur.
     * - Un compte "dépôt" (intervenant/bénéficiaire) ne gère que SES PROPRES
     *   documents (voir EspaceDossier.jsx), jamais ceux d'un autre déposant.
     *
     * Pour tout le reste du personnel interne (Editor, Éditeur {service},
     * Responsable Secteur générique/spécialisé...), la gestion suit la même
     * règle que la visibilité elle-même — PAS de permission archiver_documents
     * exigée ici : vérifié qu'aucun rôle "Éditeur {service}" ni "Responsable
     * Secteur" ne l'a réellement (voir RoleSeeder), et que Responsable Secteur
     * a un accès transverse (service_metier_id NULL, exclut_service_metier_id
     * pour Comptabilité) qu'une simple comparaison de service aurait cassé à
     * tort. Resserrer au-delà de Viewer/dépôt demanderait de clarifier
     * d'abord la vraie règle métier voulue, pas de la deviner ici.
     */
    private function peutGererDocument(DocumentArchive $document, Utilisateurs $user): bool
    {
        if ($user->estViewer()) {
            return false;
        }

        if ($user->estCompteDepot()) {
            return $document->utilisateur_id === $user->id;
        }

        return true;
    }

    /**
     * Portée des partages reçus par l'utilisateur connecté : les siens en
     * direct, OU ceux adressés à un de ses services (transmission de service à
     * service) — le widget "Documents reçus" annonce couvrir les deux, mais ne
     * récupérait jusqu'ici que les partages nominatifs (destinataire_utilisateur_id),
     * jamais ceux adressés uniquement à un service (destinataire_utilisateur_id
     * NULL, service_metier_id renseigné à la place).
     */
    private function scopePartagesRecus(Request $request)
    {
        $user = auth('api')->user();
        $serviceIds = $user->serviceMetierIds();

        return Share::with(['shareable.categorieDocument', 'user.personnels', 'serviceMetier'])
            ->whereIn('type_partage', ['interne', 'service'])
            ->where(function ($q) use ($user, $serviceIds) {
                $q->where('destinataire_utilisateur_id', $user->id)
                    ->orWhereIn('service_metier_id', $serviceIds);
            });
    }

    /**
     * Documents récemment partagés (par un collègue ou par transmission de
     * service) et pas encore lus par l'utilisateur connecté — volontairement
     * limité aux non-lus : une fois consultés ou marqués lus, ils sortent de
     * cette liste, qui se comporte comme une vraie boîte de réception plutôt
     * qu'un historique qui ne se vide jamais.
     */
    public function partagesRecus(Request $request)
    {
        $partages = $this->scopePartagesRecus($request)
            ->whereNull('lu_le')
            ->latest()
            ->limit((int) $request->query('limit', 6))
            ->get();

        return response()->json($partages, 200);
    }

    /**
     * Marque un partage reçu comme lu — appelé à l'ouverture du document
     * depuis le widget, ou manuellement.
     */
    public function marquerPartageLu(Share $share)
    {
        $user = auth('api')->user();
        $viaService = $share->service_metier_id && $user->serviceMetierIds()->contains($share->service_metier_id);
        if ($share->destinataire_utilisateur_id !== $user->id && !$viaService) {
            return response()->json(['error' => "Ce partage ne vous est pas adressé."], 403);
        }

        if (!$share->lu_le) {
            $share->update(['lu_le' => now()]);
        }

        return response()->json($share, 200);
    }

    /**
     * Marque tous les partages reçus non lus comme lus d'un coup (bouton
     * "Tout marquer comme lu" du widget).
     */
    public function marquerTousPartagesLus(Request $request)
    {
        $this->scopePartagesRecus($request)->whereNull('lu_le')->update(['lu_le' => now()]);

        return response()->json(['message' => 'Partages marqués comme lus.'], 200);
    }

    /**
     * Les motifs de refus d'un dépôt, en clair et en français : c'est ce texte que
     * la personne lit à l'écran (voir frontend/src/utils/erreurs.js). Sans eux,
     * Laravel répond en anglais (« The file field must not be greater than 32048
     * kilobytes ») ou, pire, l'écran n'affichait qu'une erreur générale.
     */
    private function messagesDepotDocument(bool $estSignalement): array
    {
        $tailleMax = $estSignalement ? '50 Mo' : '31 Mo';
        $trop = "Ce fichier est trop volumineux (maximum {$tailleMax}). Réduisez-le ou découpez-le, puis réessayez.";
        $format = "Ce type de fichier n'est pas accepté. Formats admis : PDF, Word, Excel, PowerPoint, OpenDocument, texte, images (JPG, PNG), audio et ZIP.";
        $incomplet = "Le fichier n'est pas arrivé en entier sur le serveur (connexion trop lente, ou fichier trop lourd pour le serveur). Réessayez.";

        return [
            'category_id.required' => 'Choisissez le dossier où ranger le document.',
            'category_id.exists' => "Ce dossier n'existe plus. Actualisez la page.",
            'type_document_id.required' => 'Choisissez le sous-dossier où ranger le document.',
            'type_document_id.exists' => "Ce sous-dossier n'existe plus ou n'appartient pas au dossier choisi. Actualisez la page.",
            'titre.required' => 'Le titre est obligatoire.',
            'titre.max' => 'Le titre est trop long (255 caractères au maximum).',
            'auteur.required' => "L'auteur est obligatoire.",
            'reference.required_without' => 'La référence est obligatoire.',
            'file.required' => 'Joignez le fichier du document.',
            'file.file' => $incomplet,
            'file.uploaded' => $incomplet,
            'file.max' => $trop,
            'file.extensions' => $format,
            'pieces_jointes.max' => 'Vous pouvez joindre 10 fichiers supplémentaires au plus.',
            'pieces_jointes.*.file' => $incomplet,
            'pieces_jointes.*.uploaded' => $incomplet,
            'pieces_jointes.*.max' => $trop,
            'pieces_jointes.*.extensions' => $format,
            'destinataires_ids.*.exists' => "Une des personnes à prévenir n'existe plus. Actualisez la liste.",
        ];
    }

    public function store(Request $request, DocumentStatusService $documentStatusService)
    {
        // Un signalement (bénéficiaire) accepte aussi la photo comme preuve (voir
        // typesDemande.js : fichierFacultatif/accepteVocal) — mais pas de vidéo :
        // ça filmerait l'auxiliaire de vie qui intervient à son domicile, ce
        // qu'on ne veut pas permettre. Le message vocal (voir VoiceRecorder.jsx)
        // peut arriver dans plusieurs formats audio selon ce que le navigateur
        // sait enregistrer (webm la plupart du temps, m4a sur Safari/iOS, qui ne
        // sait pas produire de webm) — tous acceptés, jamais de vidéo. Autorisé
        // sur tous les types de dépôt, pas seulement les signalements : le micro
        // est proposé partout où VoiceRecorder est utilisé.
        $typeDocument = TypeDocument::find($request->input('type_document_id'));
        $estSignalement = $typeDocument && str_starts_with($typeDocument->libelle, 'Signalement');
        $mimesAudio = 'webm,m4a,mp3,wav,ogg';
        // 'extensions' (extension déclarée par le client) plutôt que 'mimes'
        // (type détecté par le contenu, via fileinfo/libmagic) : sur cette
        // machine, un vrai .pptx/.docx (fichiers OOXML = zip) de plusieurs Mo
        // est parfois détecté comme "application/octet-stream" au lieu de son
        // vrai type, ce qui faisait rejeter à tort des fichiers Office
        // légitimes. Moins strict côté sécurité, mais l'upload est déjà
        // réservé à des comptes authentifiés (personnel interne ou dépôt).
        $regleFichier = $estSignalement
            ? "required|file|extensions:pdf,doc,docx,odt,jpg,jpeg,png,{$mimesAudio}|max:51200"
            : "required|file|extensions:pdf,doc,docx,odt,ppt,pptx,odp,csv,xls,xlsx,ods,txt,rtf,zip,jpg,jpeg,png,{$mimesAudio}|max:32048";

        $validatedData = $request->validate([
            'category_id' => 'required|integer|exists:categorie_documents,id',
            'type_document_id' => [
                'required',
                'integer',
                Rule::exists('type_documents', 'id')->where('categorie_id', $request->input('category_id')),
            ],
            'titre' => 'required|string|max:255',
            'auteur' => 'required|string|max:255',
            'resume' => 'nullable|string',
            // Valeur canonique (toujours en français, ex: "Salaire") pour une
            // réclamation — distincte du libellé traduit affiché/injecté dans le PDF,
            // pour permettre de filtrer/grouper de façon fiable quelle que soit la
            // langue active au moment du dépôt.
            'objet' => 'nullable|string|max:100',
            // Pas requis pour un courrier (sens_courrier renseigné) : la
            // référence est recalculée côté serveur juste plus bas
            // (genererReferenceCourrier), jamais celle envoyée par le client.
            'reference' => 'required_without:sens_courrier|string|max:255',
            'file_create_date' => 'required|integer',
            'duree_conservation_annees' => 'nullable|integer|min:1|max:99',
            'niveau_confidentialite' => 'nullable|string|in:PUBLIC,INTERNE,CONFIDENTIEL,STRICTEMENT_CONFIDENTIEL',
            'personnel_concerne_id' => 'nullable|integer|exists:personnels,id',
            'nom_personne_concernee' => 'nullable|string|max:255',
            // Texte reconnu par OCR côté navigateur au moment du scan (voir
            // scannerEngine.js), ou transcrit depuis un message vocal (voir
            // VoiceRecorder.jsx) — seulement pour la recherche, jamais affiché
            // comme un champ à part entière.
            'texte_extrait' => 'nullable|string',
            // Champs structurés du formulaire "Nouveau courrier" (voir CourrierForm.jsx)
            // — tous nullable, seul un sous-ensemble est rempli selon sens_courrier.
            'sens_courrier' => 'nullable|string|in:entrant,sortant',
            'type_envoi' => 'nullable|string|max:100',
            'numero_recommande' => 'nullable|string|max:255',
            'nombre_documents' => 'nullable|integer|min:0',
            'date_envoi' => 'nullable|date',
            'date_reception' => 'nullable|date',
            'expediteur_nom' => 'nullable|string|max:255',
            'expediteur_adresse' => 'nullable|string|max:255',
            'destinataire_nom' => 'nullable|string|max:255',
            'destinataire_adresse' => 'nullable|string|max:255',
            'montant' => 'nullable|numeric|min:0',
            // Payé/Prélèvement/Traité ne se choisissent pas à la création : ce sont
            // des états "finaux" posés depuis resoudreCourrier() ci-dessous.
            // "Déclaré" (ex: arrêt maladie déclaré) : ajouté sur demande explicite.
            'etat_courrier' => 'nullable|string|in:En attente,Enregistré,Déclaré,Déposé,Contesté,Répondu,N/C',
            'deadline_courrier' => 'nullable|date',
            'file' => $regleFichier,
            // Uniquement pertinent pour un archivage manuel interne (voir plus
            // bas) — un dépôt externe (compte dépôt) suit toujours le circuit
            // de validation complet, ces champs sont ignorés dans ce cas.
            // La règle 'boolean' de Laravel n'accepte que true/false/1/0/"1"/"0"
            // au sens strict — pas la chaîne "true" que FormData.append()
            // envoie forcément depuis le navigateur (tout y est stringifié) :
            // 'in' couvre les deux écritures ; $request->boolean() ci-dessous
            // sait déjà lire "true" correctement.
            'deja_traite' => ['sometimes', Rule::in(['0', '1', 'true', 'false'])],
            'delai_jours' => 'nullable|integer|min:1|max:365',
            // Qui prévenir de ce dépôt : tout le personnel interne, une liste
            // précise, ou personne du tout — 'destinataires_mode' est la source
            // de vérité (un tableau vide, seul, ne suffit pas à distinguer
            // "tous" de "personne", voir DestinatairesNotificationField.jsx).
            'destinataires_mode' => 'nullable|string|in:tous,specifiques,aucune',
            'destinataires_ids' => 'nullable|array',
            'destinataires_ids.*' => 'integer|exists:utilisateurs,id',
            // Fichiers supplémentaires déposés avec le document principal (ex:
            // un courrier et la pièce qui l'accompagnait) — voir CourrierForm.jsx.
            // Même règle que 'file' mais sans "required", chaque fichier reste
            // individuellement optionnel.
            'pieces_jointes' => 'nullable|array|max:10',
            'pieces_jointes.*' => str_replace('required|', '', $regleFichier),
        ], $this->messagesDepotDocument($estSignalement));

        // Le gel d'un dossier (voir CategorieController::verrouiller) ne bloque
        // que l'archivage interne — jamais les dépôts externes (réclamation,
        // signalement, congés, prestation), qui passent par ce même endpoint
        // mais ne « parcourent » pas le dossier comme le fait le personnel.
        $utilisateurCourant = auth('api')->user();
        $archivageManuelInterne = !$utilisateurCourant->estCompteDepot();
        if ($archivageManuelInterne) {
            $categorieCible = CategorieDocument::find($validatedData['category_id']);
            if ($categorieCible?->estVerrouille()) {
                return response()->json(['error' => 'Ce dossier est verrouillé — déverrouillez-le avant d\'y archiver un document.'], 423);
            }
        } else {
            // Dépôt externe (bénéficiaire/intervenant, espace/:type) : range
            // automatiquement dans un vrai sous-dossier à son nom (créé au
            // premier dépôt, réutilisé ensuite) plutôt que de laisser le
            // document à plat au niveau du type — c'est ce sous-dossier que
            // le personnel voit et gère depuis OpenFolder, sans qu'un
            // regroupement automatique par rôle ait besoin d'être recalculé
            // à l'affichage.
            $nomPersonne = trim($validatedData['nom_personne_concernee'] ?? '') ?: $utilisateurCourant->nom;
            if ($nomPersonne) {
                $dossierPersonne = TypeDocument::firstOrCreate([
                    'categorie_id' => $validatedData['category_id'],
                    'parent_id' => $validatedData['type_document_id'],
                    'libelle' => $nomPersonne,
                ]);
                $validatedData['type_document_id'] = $dossierPersonne->id;
            }
        }

        // "Déjà traité" n'a de sens que pour un archivage manuel interne (ex: une
        // note de service qu'un membre du personnel classe lui-même) — un dépôt
        // externe (compte dépôt) suit toujours le circuit de validation complet,
        // qui décide seul de quand le document est traité.
        $dejaTraite = $archivageManuelInterne && $request->boolean('deja_traite');
        // La validation 'integer' garantit que la valeur EST numérique, mais ne
        // convertit pas son type PHP — un champ multipart reste une string
        // ("5"), que Carbon::addDays() (typé strictement int|float) refuse.
        $delaiJours = isset($validatedData['delai_jours']) ? (int) $validatedData['delai_jours'] : null;
        $echeanceTraitement = ($archivageManuelInterne && !$dejaTraite && $delaiJours)
            ? now()->addDays($delaiJours)->toDateString()
            : null;
        $statutInitial = $dejaTraite ? StatutDocument::VALIDE_ET_TRAITE->value : StatutDocument::SOUMIS->value;
        // Même restriction que deja_traite/delai_jours : un dépôt externe suit
        // toujours son circuit de validation habituel (tout le personnel
        // interne informé), le choix des destinataires n'a de sens que pour
        // un archivage manuel. null = personnel du service (comportement par
        // défaut) ; [] = personne explicitement ; [ids] = liste précise.
        $destinatairesIds = $archivageManuelInterne
            ? match ($validatedData['destinataires_mode'] ?? 'tous') {
                'aucune' => [],
                // Jamais un compte dépôt (intervenant, bénéficiaire), même
                // si son id arrivait ici : l'information reste interne.
                'specifiques' => Utilisateurs::interne()->whereIn('id', $validatedData['destinataires_ids'] ?? [])->pluck('id')->all(),
                default => null,
            }
            : null;

        // Un archivage manuel interne n'a plus de sélecteur "Personnel concerné"
        // dans l'interface (redondant avec "Prévenir") — ça remonte directement
        // à la personne qui archive, comme pour un dépôt externe.
        $personnelConcerneId = $validatedData['personnel_concerne_id'] ?? null;
        $nomPersonneConcernee = $validatedData['nom_personne_concernee'] ?? null;
        if ($archivageManuelInterne && empty($personnelConcerneId) && empty($nomPersonneConcernee)) {
            $personnelConcerneId = Personnels::where('utilisateur_id', $utilisateurCourant->id)->value('id');
            if (!$personnelConcerneId) {
                $nomPersonneConcernee = $utilisateurCourant->nom;
            }
        }

        // Un courrier ignore toujours la référence envoyée par le client —
        // voir genererReferenceCourrier() : recalculée ici, pas reprise de
        // l'aperçu de CourrierForm.jsx, pour rester juste même en cas de
        // dépôts concurrents.
        if (!empty($validatedData['sens_courrier'])) {
            $dateReferenceCourrier = $validatedData['sens_courrier'] === 'entrant'
                ? ($validatedData['date_reception'] ?? null)
                : ($validatedData['date_envoi'] ?? null);
            $validatedData['reference'] = $this->genererReferenceCourrier($validatedData['sens_courrier'], $dateReferenceCourrier);
        }

        $data = [
            'utilisateur_id' => auth('api')->id(),
            'personnel_concerne_id' => $personnelConcerneId,
            'nom_personne_concernee' => empty($personnelConcerneId) ? $nomPersonneConcernee : null,
            'categorie_id' => $validatedData['category_id'],
            'type_document_id' => $validatedData['type_document_id'],
            'titre_document' => $validatedData['titre'],
            'auteur' => $validatedData['auteur'],
            // Colonne NOT NULL en base : chaîne vide plutôt que null si omis,
            // pas la peine d'une migration pour un champ qui n'a aucune
            // raison d'être obligatoire (une "Note de service" n'a pas
            // toujours besoin d'un résumé écrit en plus du fichier).
            'resume' => $validatedData['resume'] ?? '',
            'objet' => $validatedData['objet'] ?? null,
            'texte_extrait' => $validatedData['texte_extrait'] ?? null,
            'code_reference' => $validatedData['reference'],
            'duree_conservation_annees' => $validatedData['duree_conservation_annees'] ?? 5,
            'niveau_confidentialite' => $validatedData['niveau_confidentialite'] ?? 'INTERNE',
            'echeance_traitement_le' => $echeanceTraitement,
            // Champs structurés "Nouveau courrier" (voir CourrierForm.jsx) — nuls
            // pour tout document qui n'est pas un courrier.
            'sens_courrier' => $validatedData['sens_courrier'] ?? null,
            'type_envoi' => $validatedData['type_envoi'] ?? null,
            'numero_recommande' => $validatedData['numero_recommande'] ?? null,
            'nombre_documents' => $validatedData['nombre_documents'] ?? null,
            'date_envoi' => $validatedData['date_envoi'] ?? null,
            'date_reception' => $validatedData['date_reception'] ?? null,
            'expediteur_nom' => $validatedData['expediteur_nom'] ?? null,
            'expediteur_adresse' => $validatedData['expediteur_adresse'] ?? null,
            'destinataire_nom' => $validatedData['destinataire_nom'] ?? null,
            'destinataire_adresse' => $validatedData['destinataire_adresse'] ?? null,
            'montant' => $validatedData['montant'] ?? null,
            'etat_courrier' => $validatedData['etat_courrier'] ?? null,
            'deadline_courrier' => $validatedData['deadline_courrier'] ?? null,
            // Il n'y a pas d'étape "brouillon" : un document déposé est directement soumis
            // à validation (sauf archivage manuel interne marqué "déjà traité", qui saute
            // directement à l'étape finale), sans action manuelle supplémentaire de l'archiviste.
            'status_doc' => $statutInitial,
        ];

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $contenu = file_get_contents($file->getRealPath());
            $checksum = hash('sha256', $contenu);

            // Avertit avant d'archiver un fichier strictement identique (même
            // contenu binaire, empreinte déjà calculée à chaque dépôt mais
            // jusqu'ici seulement utilisée pour vérifier l'intégrité — voir
            // verifierIntegrite()) à un document déjà présent — sans bloquer :
            // un vrai besoin de déposer deux fois le même fichier reste
            // possible via "ignorer_doublon". Ne signale que les doublons
            // VISIBLES par l'utilisateur (restreindreParVisibilite) pour ne
            // jamais révéler l'existence d'un document confidentiel d'un
            // autre service.
            if (!$request->boolean('ignorer_doublon')) {
                $requeteDoublon = DocumentArchive::where('checksum_sha256', $checksum)->with(['categorieDocument', 'utilisateur']);
                $this->restreindreParVisibilite($requeteDoublon, auth('api')->user());
                $doublon = $requeteDoublon->first();
                if ($doublon) {
                    return response()->json([
                        'doublon' => true,
                        'document_existant' => [
                            'id' => $doublon->id,
                            'titre_document' => $doublon->titre_document,
                            'dossier' => $doublon->categorieDocument?->libelle_cat,
                            // Pour que le front puisse proposer un lien direct
                            // "Voir ce document" (/view/{id}/{extension}) —
                            // demande explicite 2026-11-17, voir
                            // ArchiverDocumentModal::DoublonDialog. Déjà visible
                            // par cet utilisateur (restreindreParVisibilite
                            // ci-dessus), le lien n'ouvre jamais rien qui ne
                            // lui serait pas déjà accessible.
                            'extension' => strtolower(pathinfo($doublon->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION)) ?: 'pdf',
                            // Qui l'a archivé, pas l'auteur du contenu (champ
                            // `auteur`, qui désigne par exemple le rédacteur
                            // d'un courrier, une personne souvent différente).
                            'archive_par' => $doublon->utilisateur?->nom,
                            'created_at' => $doublon->created_at,
                        ],
                    ], 409);
                }
            }

            // Extension déclarée par le client, pas $file->extension() (déduite du
            // type MIME détecté par le contenu) : un vrai .pptx/.docx volumineux se
            // fait parfois détecter comme "application/octet-stream" sur cette
            // machine (voir la règle 'extensions' plus haut, même raison), ce qui
            // ferait enregistrer le fichier sous une extension ".bin" erronée.
            $extension = strtolower($file->getClientOriginalExtension());
            // Nom de stockage opaque (UUID), jamais basé sur le titre : deux
            // documents du même dossier avec le même titre (ex: "Avis
            // d'échéance", un courrier récurrent mensuel) généraient le même
            // chemin et le second écrasait SILENCIEUSEMENT le fichier du
            // premier sur le disque — les deux lignes en base gardaient leurs
            // propres métadonnées (titre/résumé/référence) mais pointaient
            // vers un seul fichier, celui du plus récent (retour utilisateur :
            // "ça ne correspond pas au fichier présent dans la base"). Le nom
            // affiché à l'utilisateur reste nom_fichier_original, jamais celui-ci
            // (voir aussi remplacerFichier()/creerCopieDocument(), déjà sûrs :
            // uniqid() plutôt que le titre).
            $nomFichier = \Illuminate\Support\Str::uuid() . '.' . $extension;
            // Dossier basé sur les identifiants (stables), jamais sur le libellé
            // affiché (modifiable) — renommer une catégorie ou un type ne doit
            // jamais nécessiter de déplacer les fichiers déjà archivés.
            $dossier = "categorie_{$data['categorie_id']}/type_{$data['type_document_id']}";
            $chemin = $dossier . '/' . $nomFichier;

            Storage::disk(config('filesystems.document_disk'))->makeDirectory($dossier);
            Storage::disk(config('filesystems.document_disk'))->put($chemin, $contenu);

            $data['nom_fichier_original'] = $file->getClientOriginalName();
            $data['chemin_stockage_serveur'] = $chemin;
            // Même logique : le type MIME "canonique" de l'extension déclarée,
            // pas celui détecté par le contenu — sinon le fichier téléchargé plus
            // tard serait servi avec un Content-Type application/octet-stream au
            // lieu du vrai type (le navigateur proposerait un téléchargement brut
            // au lieu d'ouvrir l'aperçu).
            $data['format_mime'] = \Symfony\Component\Mime\MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? $file->getMimeType();
            $data['taille'] = $file->getSize();
            $data['checksum_sha256'] = $checksum;
            // Le front envoie File.lastModified, en millisecondes — pas des secondes.
            $data['file_create_date'] = \Carbon\Carbon::createFromTimestampMs($validatedData['file_create_date'])->toDateString();
        }

        try {
            DB::beginTransaction();
            $document = DocumentArchive::create($data);

            // Les personnes précises prévenues sont gardées : elles retrouvent
            // ce document dans « Ce qui me concerne » (page À traiter).
            if (!empty($destinatairesIds)) {
                $document->destinataires()->sync($destinatairesIds);
            }

            // Fichiers supplémentaires (voir la règle 'pieces_jointes' plus haut) —
            // même dossier que le fichier principal, mais préfixés par leur
            // position pour ne jamais entrer en collision entre eux ni avec lui.
            if ($request->hasFile('pieces_jointes')) {
                $dossierPieces = "categorie_{$data['categorie_id']}/type_{$data['type_document_id']}";
                Storage::disk(config('filesystems.document_disk'))->makeDirectory($dossierPieces);
                foreach ($request->file('pieces_jointes') as $index => $piece) {
                    $contenuPiece = file_get_contents($piece->getRealPath());
                    $extensionPiece = strtolower($piece->getClientOriginalExtension());
                    $cheminPiece = $dossierPieces . '/' . $document->id . '_piece_' . ($index + 1) . '.' . $extensionPiece;
                    Storage::disk(config('filesystems.document_disk'))->put($cheminPiece, $contenuPiece);

                    DocumentPieceJointe::create([
                        'document_archive_id' => $document->id,
                        'nom_fichier_original' => $piece->getClientOriginalName(),
                        'chemin_stockage_serveur' => $cheminPiece,
                        'format_mime' => \Symfony\Component\Mime\MimeTypes::getDefault()->getMimeTypes($extensionPiece)[0] ?? $piece->getMimeType(),
                        'taille' => $piece->getSize(),
                    ]);
                }
            }

            HistoriqueStatut::create([
                'document_archive_id' => $document->id,
                'utilisateur_id' => auth('api')->id(),
                'ancien_statut' => null,
                'nouveau_statut' => $statutInitial,
                'date_changement' => now(),
                'motif_changement' => $dejaTraite ? 'Archivé directement (déjà traité)' : 'Dépôt du document',
            ]);

            DB::commit();

            // Même "déjà traité" (rien à valider), on prévient qui a été choisi —
            // notifierValidateurs() adapte le contenu de la notification selon
            // $dejaTraite pour ne jamais laisser croire à une action attendue.
            $documentStatusService->notifierValidateurs($document, null, $destinatairesIds, $dejaTraite);
            broadcast(new DocumentStatutMisAJour($document));
            $this->lancerAnalyseIaSiNecessaire($document);

            return response()->json(['message' => 'Document créé avec succès', 'document' => $document], 201);
        } catch (\Throwable $th) {
            DB::rollback();
            report($th);
            return response()->json([
                'error' => "L'enregistrement du document a échoué. Réessayez dans quelques instants.",
                'reference' => \App\Support\ReferenceErreur::de($th),
            ], 500);
        }
    }

    /**
     * Partage un document, soit avec un collègue (personnel de l'application),
     * soit par email avec un particulier externe. Dans les deux cas, l'envoi
     * se fait par e-mail, avec le document en pièce jointe.
     */
    public function share(Request $request, DocumentArchive $document)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        // Accepte soit l'ancien format (un seul id, pour compatibilité), soit
        // un tableau — voir normaliserIds() : permet de partager avec
        // plusieurs collègues ou plusieurs services en un seul envoi.
        $validated = $request->validate([
            'destinataire_utilisateur_id' => 'nullable|integer|exists:utilisateurs,id',
            'destinataire_utilisateur_ids' => 'nullable|array',
            'destinataire_utilisateur_ids.*' => 'integer|exists:utilisateurs,id',
            'email' => 'nullable|email',
            'service_metier_id' => 'nullable|integer|exists:services_metier,id',
            'service_metier_ids' => 'nullable|array',
            'service_metier_ids.*' => 'integer|exists:services_metier,id',
            'message' => 'nullable|string|max:1000',
        ]);

        $destinataireIds = $this->normaliserIds($validated, 'destinataire_utilisateur_id', 'destinataire_utilisateur_ids');
        $serviceIds = $this->normaliserIds($validated, 'service_metier_id', 'service_metier_ids');
        $email = $validated['email'] ?? null;

        $modesRenseignes = array_filter([count($destinataireIds) > 0, (bool) $email, count($serviceIds) > 0]);
        if (count($modesRenseignes) !== 1) {
            return response()->json(['error' => 'Veuillez choisir un seul mode : un ou plusieurs collègues, un ou plusieurs services métier, ou un email.'], 422);
        }

        $expediteur = auth('api')->user();
        $message = $validated['message'] ?? null;

        if (!empty($serviceIds)) {
            $resultats = array_map(fn ($id) => $this->partagerDocumentVersService($document, $expediteur, $id, $message), $serviceIds);
            return $this->reponsePartageMultiple($resultats);
        }

        if (!empty($destinataireIds)) {
            $resultats = array_map(fn ($id) => $this->partagerDocumentVersPersonne($document, $expediteur, $id, $message), $destinataireIds);
            return $this->reponsePartageMultiple($resultats);
        }

        // Partage externe : toujours un seul email — un lien d'accès sécurisé est
        // personnel (voir Share::genererAccesExterne()), en envoyer plusieurs
        // identiques à des adresses différentes n'aurait pas de sens.
        try {
            $share = $document->shares()->create([
                'utilisateur_id' => $expediteur->id,
                'email_destinataire' => $email,
                'type_partage' => 'email',
                'message' => $message,
                'permissions' => 'read',
            ]);

            $token = $share->genererAccesExterne();
            $lien = \App\Support\Espaces::lien(rtrim(config('app.frontend_url'), '/') . '/partage/' . $token);

            Mail::to($email)->send(new DocumentSharedExternalMail($document, $expediteur->nom, $message, $lien));

            return response()->json(['message' => 'Document partagé avec succès.'], 200);
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => "L'envoi du document a échoué. Réessayez dans quelques instants."], 500);
        }
    }

    /**
     * Fusionne l'ancien champ singulier (compatibilité) et le nouveau tableau
     * en une seule liste d'ids uniques — voir share()/CategorieController::share().
     */
    private function normaliserIds(array $validated, string $cleSingulier, string $cleTableau): array
    {
        $ids = $validated[$cleTableau] ?? [];
        if (!empty($validated[$cleSingulier])) {
            $ids[] = $validated[$cleSingulier];
        }
        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Résume les résultats d'un partage vers plusieurs destinataires (personnes
     * ou services) en une seule réponse HTTP — succès si au moins un envoi a
     * abouti, avec le détail des éventuels échecs dans le message.
     */
    private function reponsePartageMultiple(array $resultats)
    {
        $reussis = array_values(array_filter($resultats, fn ($r) => $r['succes']));
        $echecs = array_values(array_filter($resultats, fn ($r) => !$r['succes']));

        if (empty($reussis)) {
            $premier = $resultats[0] ?? null;
            return response()->json(['error' => $premier['erreur'] ?? 'Le partage a échoué.'], 422);
        }

        $noms = implode(', ', array_map(fn ($r) => $r['nom'], $reussis));
        $message = count($resultats) === 1
            ? "Document partagé avec succès ({$noms})."
            : "Document partagé avec {$noms}." . (count($echecs) ? ' (' . count($echecs) . ' échec(s) : ' . implode(', ', array_map(fn ($r) => $r['nom'], $echecs)) . ')' : '');

        return response()->json(['message' => $message], 200);
    }

    /**
     * Partage vers UN collègue — extrait de share() pour être appelée en
     * boucle (plusieurs destinataires possibles depuis le multi-sélection
     * côté front, voir ShareDocumentModal.jsx).
     */
    private function partagerDocumentVersPersonne(DocumentArchive $document, Utilisateurs $expediteur, int $destinataireId, ?string $message): array
    {
        $destinataire = Utilisateurs::find($destinataireId);
        if (!$destinataire) {
            return ['succes' => false, 'nom' => "#{$destinataireId}", 'erreur' => 'Destinataire introuvable.'];
        }

        try {
            $document->shares()->create([
                'utilisateur_id' => $expediteur->id,
                'destinataire_utilisateur_id' => $destinataire->id,
                'type_partage' => 'interne',
                'message' => $message,
                'permissions' => 'read',
            ]);

            Mail::to($destinataire->mail)->send(new DocumentSharedMail($document, $expediteur->nom, $message, false));
            $destinataire->notify(new DocumentSharedNotification($document, $expediteur->nom, $message, expediteurId: $expediteur->id));

            return ['succes' => true, 'nom' => $destinataire->nom];
        } catch (\Throwable $th) {
            report($th);
            return ['succes' => false, 'nom' => $destinataire->nom, 'erreur' => "L'envoi a échoué."];
        }
    }

    /**
     * Transmet le document à tous les membres d'un service métier (ex: le service RH
     * transmet un CV au service Qualité) : chacun reçoit l'email de partage et une
     * notification, sans passer par le workflow de validation du document. Extrait
     * de share() pour être appelée en boucle (plusieurs services possibles).
     */
    private function partagerDocumentVersService(DocumentArchive $document, Utilisateurs $expediteur, int $serviceMetierId, ?string $message): array
    {
        $service = ServiceMetier::find($serviceMetierId);
        if (!$service) {
            return ['succes' => false, 'nom' => "#{$serviceMetierId}", 'erreur' => 'Service introuvable.'];
        }

        $membres = Utilisateurs::whereHas('roles', function ($query) use ($serviceMetierId) {
            $query->where('service_metier_id', $serviceMetierId);
        })->where('id', '!=', $expediteur->id)->get();

        if ($membres->isEmpty()) {
            return ['succes' => false, 'nom' => $service->nom_service, 'erreur' => "Aucun membre trouvé dans le service {$service->nom_service}."];
        }

        $envoisReussis = 0;

        foreach ($membres as $membre) {
            try {
                Mail::to($membre->mail)->send(new DocumentSharedMail($document, $expediteur->nom, $message, false, $service->nom_service));
                $membre->notify(new DocumentSharedNotification($document, $expediteur->nom, $message, $service->nom_service));

                $document->shares()->create([
                    'utilisateur_id' => $expediteur->id,
                    'destinataire_utilisateur_id' => $membre->id,
                    'type_partage' => 'service',
                    'message' => $message,
                    'service_metier_id' => $service->id,
                    'permissions' => 'read',
                ]);

                $envoisReussis++;
            } catch (\Throwable $th) {
                report($th);
            }
        }

        if ($envoisReussis === 0) {
            return ['succes' => false, 'nom' => $service->nom_service, 'erreur' => "La transmission au service {$service->nom_service} a échoué."];
        }

        return ['succes' => true, 'nom' => "{$service->nom_service} ({$envoisReussis} destinataire(s))"];
    }

    /**
     * Épingle un document en favori pour l'utilisateur connecté — même
     * mécanisme que CategorieController::favorite() (relation polymorphique
     * Favorite, déjà exposée par DocumentArchive::favorites()).
     */
    public function favorite(Request $request, DocumentArchive $document)
    {
        $document->favorites()->firstOrCreate(['utilisateur_id' => auth('api')->id()]);

        return response()->json(['message' => 'Document épinglé avec succès.']);
    }

    public function unfavorite(Request $request, DocumentArchive $document)
    {
        $document->favorites()->where('utilisateur_id', auth('api')->id())->delete();

        return response()->json(['message' => 'Document retiré des favoris.']);
    }

    public function show(Request $request, int $doc_id)
    {
        $document = DocumentArchive::with('utilisateur', 'categorieDocument', 'typeDocument')->findOrFail($doc_id);

        // Un document dont le fichier a été effacé côté stockage (voir
        // documents:nettoyer-fichiers-perdus, suite au bug d'écrasement par
        // titre) renvoyait une erreur 500 brute ici (Storage::get(null)) au
        // lieu d'un message clair — mieux vaut le dire que planter.
        if (!$document->chemin_stockage_serveur) {
            return response()->json(['error' => "Le fichier de ce document n'est plus disponible. Il doit être réarchivé."], 404);
        }

        $response = response($this->lireAvecCache($document))
            ->header('Content-Type', $document->format_mime ?? 'application/octet-stream');

        if ($request->boolean('download')) {
            $extension = pathinfo($document->chemin_stockage_serveur, PATHINFO_EXTENSION);
            $nomTelecharge = $document->nom_fichier_original ?: ($document->titre_document . '.' . $extension);
            $response->header('Content-Disposition', 'attachment; filename="' . $nomTelecharge . '"');
        }

        return $response;
    }

    /**
     * Lit le contenu d'un document en passant par un cache local (disque
     * "local", jamais exposé au web) plutôt que de relire le disque de
     * stockage (SFTP en prod) à chaque consultation — chaque connexion SFTP
     * a un coût fixe (authentification) qui rendait l'ouverture répétée d'un
     * même document lente, même pour des fichiers de quelques centaines de Ko.
     *
     * Sûr par construction : chemin_stockage_serveur change à chaque nouvelle
     * version d'un fichier (voir remplacerFichier()), donc une entrée de
     * cache ne peut jamais correspondre à un contenu périmé. Le cache est
     * volontairement non borné en taille mais nettoyé par ancienneté
     * d'inactivité — voir la commande documents:nettoyer-cache.
     */
    private function lireAvecCache(DocumentArchive $document): string
    {
        $disqueCache = Storage::disk('local');
        $cheminCache = 'cache_documents/' . $document->chemin_stockage_serveur;

        if ($disqueCache->exists($cheminCache)) {
            // Rafraîchit la date de dernière consultation (utilisée par le
            // nettoyage) sans relire/réécrire le contenu.
            @touch($disqueCache->path($cheminCache));
            return $disqueCache->get($cheminCache);
        }

        $contenu = Storage::disk(config('filesystems.document_disk'))->get($document->chemin_stockage_serveur);

        try {
            $disqueCache->put($cheminCache, $contenu);
        } catch (\Throwable $th) {
            // Un souci d'écriture du cache (disque plein...) ne doit jamais
            // empêcher de servir le document — juste repartir chercher sur
            // SFTP à la prochaine consultation.
            report($th);
        }

        return $contenu;
    }

    /**
     * Métadonnées JSON du document (titre, statut, catégorie...), sans le contenu du fichier.
     */
    public function meta(DocumentArchive $document)
    {
        $user = auth('api')->user();

        if (!$this->documentEstVisiblePar($document, $user)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        // 'typeDocument.parent' : un dépôt externe (voir store() ci-dessus) est
        // maintenant rangé dans un vrai sous-dossier au nom du déposant, pas
        // directement dans le type demandé (ex: "Demande de congés") — le
        // frontend a besoin du parent pour reconnaître le type réel malgré
        // cette imbrication (voir estDemandeDeConges/estReclamation/
        // estDemandePaie dans DocView.jsx).
        $document->load('utilisateur', 'categorieDocument', 'typeDocument.parent', 'personnelConcerne', 'suiviDelaiActif.etapeWorkflow', 'verrouillePar');
        $document->is_favorite = $document->favorites()->where('utilisateur_id', $user->id)->exists();
        // Un destinataire de partage (direct ou via son service — même portée
        // que scopePartagesRecus()) peut ranger le document dans un dossier
        // précis sans avoir besoin de la permission archiver_documents : voir
        // canManageDocument dans DocView.jsx.
        $document->partage_avec_moi = Share::where('shareable_type', DocumentArchive::class)
            ->where('shareable_id', $document->id)
            ->whereIn('type_partage', ['interne', 'service'])
            ->where(function ($q) use ($user) {
                $q->where('destinataire_utilisateur_id', $user->id)
                    ->orWhereIn('service_metier_id', $user->serviceMetierIds());
            })
            ->exists();

        return response()->json($document, 200);
    }

    /**
     * Liens signés à durée limitée (2h) vers le fichier — show()/downloadVersion()
     * exigent une signature valide et ne peuvent pas porter d'en-tête Authorization
     * (ils sont utilisés en src/href direct par le navigateur : balise <img>,
     * <iframe>, lien de téléchargement). La visibilité est donc vérifiée ici, une
     * fois, avant de délivrer un lien qui contourne ensuite l'authentification
     * classique — sans ça, le fichier serait accessible à quiconque devine l'ID.
     */
    public function lienFichier(DocumentArchive $document)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        return response()->json([
            'affichage' => URL::temporarySignedRoute('documents.show', now()->addHours(2), ['doc_id' => $document->id]),
            'telechargement' => URL::temporarySignedRoute('documents.show', now()->addHours(2), ['doc_id' => $document->id, 'download' => 1]),
        ], 200);
    }

    /**
     * Même principe que lienFichier(), pour le téléchargement d'une ancienne version.
     */
    public function lienFichierVersion(DocumentArchive $document, int $versionId)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $document->versions()->where('id', $versionId)->firstOrFail();

        return response()->json([
            'telechargement' => URL::temporarySignedRoute('documents.versions.download', now()->addHours(2), ['document' => $document->id, 'versionId' => $versionId]),
        ], 200);
    }

    /**
     * Même principe que lienFichier(), pour le téléchargement d'une pièce
     * jointe supplémentaire (voir DocumentPieceJointe).
     */
    public function lienFichierPieceJointe(DocumentArchive $document, int $pieceId)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $document->piecesJointes()->where('id', $pieceId)->firstOrFail();

        return response()->json([
            'telechargement' => URL::temporarySignedRoute('documents.pieces-jointes.download', now()->addHours(2), ['document' => $document->id, 'pieceId' => $pieceId]),
            // Deux liens distincts, et non un paramètre ajouté après coup : la
            // signature couvre la query string, un « &inline=1 » collé derrière
            // la ferait échouer. Celui-ci ouvre la pièce dans un onglet
            // (le bouton « Voir » du détail d'un courrier) plutôt que de la
            // téléverser dans le dossier des téléchargements.
            'apercu' => URL::temporarySignedRoute('documents.pieces-jointes.download', now()->addHours(2), ['document' => $document->id, 'pieceId' => $pieceId, 'inline' => 1]),
        ], 200);
    }

    public function downloadPieceJointe(Request $request, DocumentArchive $document, int $pieceId)
    {
        $piece = $document->piecesJointes()->where('id', $pieceId)->firstOrFail();

        // inline : regarder la pièce sans la télécharger. Les navigateurs
        // n'affichent en ligne que ce qu'ils savent rendre (PDF, images) et
        // téléchargent le reste d'eux-mêmes — pas la peine de filtrer ici.
        $disposition = $request->boolean('inline') ? 'inline' : 'attachment';

        return response(Storage::disk(config('filesystems.document_disk'))->get($piece->chemin_stockage_serveur))
            ->header('Content-Type', $piece->format_mime ?? 'application/octet-stream')
            ->header('Content-Disposition', $disposition . '; filename="' . $piece->nom_fichier_original . '"');
    }

    /**
     * Supprime une pièce jointe supplémentaire (fichier + ligne), par exemple
     * après l'avoir ajoutée par erreur à l'enregistrement d'un courrier.
     */
    public function destroyPieceJointe(DocumentArchive $document, int $pieceId)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $piece = $document->piecesJointes()->where('id', $pieceId)->firstOrFail();
        Storage::disk(config('filesystems.document_disk'))->delete($piece->chemin_stockage_serveur);
        $piece->delete();

        return response()->json(['message' => 'Pièce jointe supprimée avec succès.'], 200);
    }

    public function versions(DocumentArchive $document)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        return response()->json($document->versions()->with('utilisateur')->get(), 200);
    }

    public function piecesJointes(DocumentArchive $document)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        // ajoutePar.personnels : qui a versé la pièce, avec son vrai nom de
        // salarié quand il existe — même convention que les versions et les
        // consultations (voir DocView.jsx, qui lit personnels[0]).
        return response()->json($document->piecesJointes()->with('ajoutePar.personnels')->get(), 200);
    }

    /**
     * Résumé d'un courrier pour la fiche de survol du registre : la dernière
     * décision (qui, quand, avec quel commentaire) et les pièces versées.
     *
     * Chargé à la demande au survol d'une ligne, et non ajouté au registre :
     * index() renvoie tous les documents visibles, y coller un historique par
     * ligne le ferait grossir pour une information qu'on ne regarde qu'une
     * ligne à la fois.
     */
    public function apercuCourrier(DocumentArchive $document)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        // reorder() : la relation trie par date croissante (voir
        // DocumentArchive::historiqueStatuts), et un orderByDesc ajouté
        // par-dessus arriverait APRÈS lui dans le SQL — donc sans effet.
        // 'statut' seulement : un renommage n'est pas une décision.
        $derniere = $document->historiqueStatuts()
            ->where('type_evenement', 'statut')
            ->with('utilisateur.personnels')
            ->reorder()
            ->orderByDesc('date_changement')
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'etat_courrier' => $document->etat_courrier,
            'statut' => $document->status_doc,
            'derniere_decision' => $derniere ? [
                'date' => $derniere->date_changement,
                'motif' => $derniere->motif_changement,
                'nouveau_statut' => $derniere->nouveau_statut,
                'utilisateur' => $derniere->utilisateur,
            ] : null,
            'pieces_jointes' => $document->piecesJointes()->with('ajoutePar.personnels')->get(),
        ], 200);
    }

    /**
     * Remplace le fichier d'un document déjà archivé : l'ancien fichier est conservé
     * (chemin distinct sur le disque) et référencé dans document_versions, afin de
     * pouvoir être retéléchargé après remplacement.
     */
    public function newVersion(Request $request, DocumentArchive $document)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $validated = $request->validate([
            'file' => 'required|file|extensions:pdf,doc,docx,odt,ppt,pptx,odp,csv,xls,xlsx,ods,txt,rtf,zip,jpg,jpeg,png|max:32048',
            'type_version' => 'nullable|string|in:majeure,mineure',
        ]);

        if ($erreur = $this->verifierVerrou($document, $utilisateur)) {
            return response()->json(['error' => $erreur], 409);
        }

        try {
            $document = $this->remplacerFichier($document, $request->file('file'), $utilisateur->id, $validated['type_version'] ?? 'mineure');
            return response()->json($document, 200);
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => "Le remplacement du fichier a échoué. Réessayez dans quelques instants."], 500);
        }
    }

    /**
     * Permet au déposant d'un document REJETÉ de le corriger lui-même (remplacer
     * le fichier) et de le renvoyer directement vers SOUMIS — sans passer par les
     * permissions internes (archiver_documents/valider_documents, réservées au
     * personnel) : strictement limité à son propre document, et seulement s'il
     * est bien au statut rejeté, donc sans risque d'usage détourné.
     */
    public function corrigerEtRenvoyer(Request $request, DocumentArchive $document, DocumentStatusService $service)
    {
        $utilisateur = auth('api')->user();

        if ((int) $document->utilisateur_id !== (int) $utilisateur->id) {
            return response()->json(['error' => "Vous ne pouvez corriger que vos propres documents."], 403);
        }

        if ($document->status_doc !== StatutDocument::INCOMPLET_REJETE->value) {
            return response()->json(['error' => "Ce document n'est pas en attente de correction."], 422);
        }

        $request->validate([
            'file' => 'required|file|extensions:pdf,doc,docx,odt,ppt,pptx,odp,csv,xls,xlsx,ods,txt,rtf,zip,jpg,jpeg,png|max:32048',
        ]);

        if ($erreur = $this->verifierVerrou($document, $utilisateur)) {
            return response()->json(['error' => $erreur], 409);
        }

        try {
            // Toujours mineure : c'est une correction du même dépôt, pas un
            // nouveau document — le compteur majeur ne bouge pas.
            $document = $this->remplacerFichier($document, $request->file('file'), $utilisateur->id, 'mineure');
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => "La correction a échoué. Réessayez dans quelques instants."], 500);
        }

        try {
            $document = $service->transitionTo($document, StatutDocument::SOUMIS->value, 'Corrigé et renvoyé par le déposant');
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => "Le fichier a été remplacé mais le renvoi a échoué. Contactez le service concerné."], 500);
        }

        return response()->json($document, 200);
    }

    /**
     * Archive la version courante puis remplace le fichier stocké — logique
     * partagée par newVersion() (personnel), corrigerEtRenvoyer() (déposant) et
     * decisionConges(). `$typeVersion` ('majeure'|'mineure') détermine comment le
     * label de version (ex: "2.3") évolue : une majeure incrémente l'entier et
     * remet le mineur à 0, une mineure incrémente juste le mineur.
     */
    private function remplacerFichier(DocumentArchive $document, $file, int $utilisateurId, string $typeVersion = 'mineure'): DocumentArchive
    {
        $document = DB::transaction(function () use ($document, $file, $utilisateurId, $typeVersion) {
            $prochainNumero = $document->versions()->count() + 1;

            // Le cliché archivé porte le label QU'AVAIT le fichier avant ce
            // remplacement — le nouveau label n'est calculé qu'après. Rien à
            // archiver si le fichier précédent était déjà perdu (voir
            // documents:nettoyer-fichiers-perdus, chemin_stockage_serveur mis à
            // null) : chemin_stockage_serveur est NOT NULL sur document_versions,
            // une tentative d'y insérer null faisait échouer tout le
            // remplacement avec une erreur 500 — justement le cas où remplacer
            // le fichier est le plus nécessaire.
            if ($document->chemin_stockage_serveur) {
                DocumentVersion::create([
                    'document_archive_id' => $document->id,
                    'numero_version' => $prochainNumero,
                    'type_version' => $typeVersion,
                    'numero_majeur' => $document->version_majeure,
                    'numero_mineur' => $document->version_mineure,
                    'utilisateur_id' => $utilisateurId,
                    'nom_fichier_original' => $document->nom_fichier_original,
                    'chemin_stockage_serveur' => $document->chemin_stockage_serveur,
                    'format_mime' => $document->format_mime,
                    'taille' => $document->taille,
                    'checksum_sha256' => $document->checksum_sha256,
                ]);
            }

            $contenu = file_get_contents($file->getRealPath());
            $dossier = "categorie_{$document->categorie_id}/type_{$document->type_document_id}";
            // Extension déclarée par le client, pas $file->extension() — voir
            // store() plus haut, même raison (fileinfo détecte parfois un vrai
            // .pptx/.docx volumineux comme "application/octet-stream").
            $extension = strtolower($file->getClientOriginalExtension());
            $nomFichier = uniqid('v' . ($prochainNumero + 1) . '_') . '.' . $extension;
            $chemin = $dossier . '/' . $nomFichier;

            Storage::disk(config('filesystems.document_disk'))->makeDirectory($dossier);
            Storage::disk(config('filesystems.document_disk'))->put($chemin, $contenu);

            $document->update([
                'nom_fichier_original' => $file->getClientOriginalName(),
                'chemin_stockage_serveur' => $chemin,
                'format_mime' => \Symfony\Component\Mime\MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? $file->getMimeType(),
                'taille' => $file->getSize(),
                'checksum_sha256' => hash('sha256', $contenu),
                'version_majeure' => $typeVersion === 'majeure' ? $document->version_majeure + 1 : $document->version_majeure,
                'version_mineure' => $typeVersion === 'majeure' ? 0 : $document->version_mineure + 1,
                // Le remplacement est l'action même que le verrou protégeait —
                // il se relâche automatiquement une fois faite, pas besoin d'un
                // appel séparé à déverrouiller().
                'verrouille_par_utilisateur_id' => null,
                'verrouille_le' => null,
                // Le contenu a changé : l'ancien texte extrait ne correspond plus
                // au fichier — remis à null pour que lancerAnalyseIaSiNecessaire()
                // (appelée juste après, hors transaction) relance une extraction
                // à jour au lieu de laisser une recherche plein texte obsolète.
                'texte_extrait' => null,
            ]);

            // Évite un historique de versions sans fin (chaque édition en
            // ajoute une) — garde seulement les plus récentes, supprime le
            // reste (ligne + fichier stocké) automatiquement.
            $this->elaguerAnciennesVersions($document);

            return $document->fresh();
        });

        $this->lancerAnalyseIaSiNecessaire($document);

        return $document;
    }

    /**
     * Nombre de versions archivées conservées par document au-delà duquel
     * les plus anciennes sont supprimées automatiquement — voir
     * remplacerFichier()/destroyVersion() (suppression manuelle en plus).
     */
    private const LIMITE_VERSIONS_CONSERVEES = 10;

    private function elaguerAnciennesVersions(DocumentArchive $document, int $limite = self::LIMITE_VERSIONS_CONSERVEES): void
    {
        $aSupprimer = $document->versions()->orderByDesc('numero_version')->skip($limite)->take(PHP_INT_MAX)->get();
        foreach ($aSupprimer as $version) {
            Storage::disk(config('filesystems.document_disk'))->delete($version->chemin_stockage_serveur);
            $version->delete();
        }
    }

    /**
     * Supprime manuellement une ancienne version (fichier + ligne) — pour
     * garder un historique gérable sans attendre l'élagage automatique.
     * Jamais la version "courante" : celle-ci n'existe qu'en tant que
     * DocumentVersion une fois remplacée, donc ce endpoint ne peut de toute
     * façon cibler que d'anciens clichés.
     */
    public function destroyVersion(DocumentArchive $document, int $versionId)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $version = $document->versions()->where('id', $versionId)->firstOrFail();
        Storage::disk(config('filesystems.document_disk'))->delete($version->chemin_stockage_serveur);
        $version->delete();

        return response()->json(['message' => 'Version supprimée avec succès.'], 200);
    }

    /**
     * `null` si l'utilisateur peut remplacer le fichier, sinon le message
     * d'erreur à renvoyer. Un verrou expiré (30 min sans action) est traité
     * comme relâché.
     */
    private function verifierVerrou(DocumentArchive $document, Utilisateurs $utilisateur): ?string
    {
        if (!$document->estVerrouille()) {
            return null;
        }
        if ((int) $document->verrouille_par_utilisateur_id === (int) $utilisateur->id) {
            return null;
        }
        if ($utilisateur->estAdministrateur()) {
            return null;
        }

        $nom = $document->verrouillePar?->nom ?? 'un autre utilisateur';
        return "Ce document est verrouillé par {$nom}. Réessayez une fois qu'il/elle aura terminé.";
    }

    /**
     * Pose un verrou pessimiste avant de remplacer un fichier, pour éviter que
     * deux personnes le fassent en même temps sans le savoir.
     */
    public function verrouiller(DocumentArchive $document)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        if ($erreur = $this->verifierVerrou($document, $utilisateur)) {
            return response()->json(['error' => $erreur], 409);
        }

        $document->update(['verrouille_par_utilisateur_id' => $utilisateur->id, 'verrouille_le' => now()]);
        return response()->json($document->fresh('verrouillePar'), 200);
    }

    /**
     * Relâche un verrou — seul celui qui l'a posé ou un administrateur peut le faire.
     */
    public function deverrouiller(DocumentArchive $document)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        if (
            $document->verrouille_par_utilisateur_id
            && (int) $document->verrouille_par_utilisateur_id !== (int) $utilisateur->id
            && !$utilisateur->estAdministrateur()
        ) {
            $nom = $document->verrouillePar?->nom ?? 'la personne ayant verrouillé';
            return response()->json(['error' => "Seul(e) {$nom} ou un administrateur peut déverrouiller ce document."], 403);
        }

        $document->update(['verrouille_par_utilisateur_id' => null, 'verrouille_le' => null]);
        return response()->json($document->fresh(), 200);
    }

    /**
     * Extensions ouvrables dans l'éditeur en ligne (OnlyOffice), par famille —
     * texte, tableur, présentation. OnlyOffice a besoin de savoir laquelle via
     * `documentType` ("word"/"cell"/"slide", voir documentTypeOnlyOffice()),
     * pas juste l'extension du fichier.
     */
    private const EXTENSIONS_EDITION_TEXTE = ['docx', 'doc', 'odt', 'rtf'];
    private const EXTENSIONS_EDITION_TABLEUR = ['xlsx', 'xls', 'ods', 'csv'];
    private const EXTENSIONS_EDITION_PRESENTATION = ['pptx', 'ppt', 'odp'];

    /**
     * "word"/"cell"/"slide" — valeurs actuelles attendues par OnlyOffice
     * (les anciennes "text"/"spreadsheet"/"presentation" sont dépréciées).
     * Retourne null si l'extension ne correspond à aucune famille éditable.
     */
    private static function documentTypeOnlyOffice(string $extension): ?string
    {
        if (in_array($extension, self::EXTENSIONS_EDITION_TEXTE, true)) {
            return 'word';
        }
        if (in_array($extension, self::EXTENSIONS_EDITION_TABLEUR, true)) {
            return 'cell';
        }
        if (in_array($extension, self::EXTENSIONS_EDITION_PRESENTATION, true)) {
            return 'slide';
        }
        return null;
    }

    /**
     * Prépare l'ouverture d'un document dans l'éditeur Word en ligne
     * (OnlyOffice, voir Fonctionnalité A/B du plan) : pose le même verrou
     * pessimiste que newVersion()/verrouiller() (un seul éditeur à la fois),
     * et retourne une configuration signée par JWT que le serveur OnlyOffice
     * exige pour accepter la session — sans ça n'importe qui pourrait
     * fabriquer sa propre config et ouvrir/modifier un document.
     */
    public function ouvrirEditionWord(DocumentArchive $document)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $extension = strtolower(pathinfo($document->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION));
        $documentType = self::documentTypeOnlyOffice($extension);
        if (!$documentType) {
            return response()->json(['error' => "Ce type de fichier ne peut pas être ouvert dans l'éditeur en ligne."], 422);
        }

        if (!config('services.onlyoffice.url') || !config('services.onlyoffice.jwt_secret')) {
            return response()->json(['error' => "L'éditeur en ligne n'est pas configuré sur ce serveur."], 503);
        }

        if ($erreur = $this->verifierVerrou($document, $utilisateur)) {
            return response()->json(['error' => $erreur], 409);
        }

        // Même verrou que verrouiller() — posé directement ici (pas d'appel
        // interne à cette action) : ouvrir l'éditeur EST la prise du verrou,
        // il se relâchera automatiquement à l'enregistrement (voir
        // remplacerFichier()) ou en fermant sans modifier (callback ci-dessous).
        $document->update(['verrouille_par_utilisateur_id' => $utilisateur->id, 'verrouille_le' => now()]);

        // La clé DOIT changer à chaque nouvelle version, sinon OnlyOffice sert
        // une copie mise en cache au lieu du fichier réellement à jour.
        $cle = substr(hash('sha256', "{$document->id}-{$document->version_majeure}-{$document->version_mineure}-{$document->updated_at}"), 0, 40);

        $config = [
            'document' => [
                'fileType' => $extension,
                'key' => $cle,
                'title' => $document->nom_fichier_original,
                'url' => URL::temporarySignedRoute('documents.show', now()->addHours(4), ['doc_id' => $document->id]),
                // Active "Enregistrer une copie sous..." dans le menu Fichier de
                // l'éditeur — déclenche l'évènement JS onRequestSaveAs côté front
                // (EditionWord.jsx), géré par enregistrerCopieWord() ci-dessous,
                // pour modifier un document sans jamais toucher la source.
                'permissions' => ['saveAs' => true],
            ],
            'documentType' => $documentType,
            'editorConfig' => [
                'mode' => 'edit',
                'callbackUrl' => \App\Support\Espaces::lien(url("/api/documents/{$document->id}/onlyoffice-callback")),
                'user' => [
                    'id' => (string) $utilisateur->id,
                    'name' => $utilisateur->nom,
                ],
                'lang' => 'fr',
                // Comme dans Word : on enregistre soi-même (bouton ou Ctrl+S),
                // pas d'enregistrement périodique silencieux en arrière-plan.
                'customization' => ['autosave' => false],
            ],
        ];
        $config['token'] = JWT::encode($config, config('services.onlyoffice.jwt_secret'), 'HS256');

        return response()->json([
            'documentServerUrl' => rtrim(config('services.onlyoffice.url'), '/'),
            'config' => $config,
        ], 200);
    }

    /**
     * Ouvre un document bureautique (Word, Excel, PowerPoint, OpenDocument)
     * en LECTURE dans OnlyOffice, pour l'aperçu de la fiche document — voir
     * la visionneuse de DocView.jsx. Trois différences essentielles avec
     * ouvrirEditionWord() :
     *
     * - aucun verrou posé : consulter un document ne doit pas empêcher les
     *   autres de l'ouvrir, encore moins de le modifier ;
     * - aucun callbackUrl : rien n'est enregistré, donc rien à rappeler ;
     * - aucune permission editer_documents_word exigée (voir routes/api.php) :
     *   il s'agit de lire, et la visibilité du document est déjà vérifiée.
     */
    public function apercuOffice(DocumentArchive $document)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $extension = strtolower(pathinfo($document->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION));
        $documentType = self::documentTypeOnlyOffice($extension);
        if (!$documentType) {
            return response()->json(['error' => "Ce type de fichier n'a pas d'aperçu bureautique."], 422);
        }

        if (!config('services.onlyoffice.url') || !config('services.onlyoffice.jwt_secret')) {
            return response()->json(['error' => "L'éditeur en ligne n'est pas configuré sur ce serveur."], 503);
        }

        $cle = substr(hash('sha256', "apercu-{$document->id}-{$document->version_majeure}-{$document->version_mineure}-{$document->updated_at}"), 0, 40);

        $config = [
            'document' => [
                'fileType' => $extension,
                'key' => $cle,
                'title' => $document->nom_fichier_original,
                'url' => URL::temporarySignedRoute('documents.show', now()->addHours(4), ['doc_id' => $document->id]),
                'permissions' => ['edit' => false, 'download' => true, 'print' => true],
            ],
            'documentType' => $documentType,
            'editorConfig' => [
                'mode' => 'view',
                'user' => [
                    'id' => (string) $utilisateur->id,
                    'name' => $utilisateur->nom,
                ],
                'lang' => 'fr',
                'customization' => ['autosave' => false],
            ],
        ];
        $config['token'] = JWT::encode($config, config('services.onlyoffice.jwt_secret'), 'HS256');

        return response()->json([
            'documentServerUrl' => rtrim(config('services.onlyoffice.url'), '/'),
            'config' => $config,
        ], 200);
    }

    /**
     * Même principe que ouvrirEditionWord(), mais pour ouvrir une ANCIENNE
     * version archivée dans l'éditeur (bouton "Modifier" sur une ligne de
     * l'onglet Versions) plutôt que le fichier courant. Pas de verrou posé
     * ici : callbackOnlyOfficeVersion() ci-dessous enregistre TOUJOURS le
     * résultat comme une nouvelle copie séparée (jamais en remplaçant le
     * document courant ni l'ancienne version elle-même) — rien à protéger
     * d'une édition concurrente.
     */
    public function ouvrirEditionVersion(DocumentArchive $document, int $versionId)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $version = $document->versions()->where('id', $versionId)->first();
        if (!$version) {
            return response()->json(['error' => "Cette version n'existe plus."], 404);
        }

        $extension = strtolower(pathinfo($version->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION));
        $documentType = self::documentTypeOnlyOffice($extension);
        if (!$documentType) {
            return response()->json(['error' => "Ce type de fichier ne peut pas être ouvert dans l'éditeur en ligne."], 422);
        }

        if (!config('services.onlyoffice.url') || !config('services.onlyoffice.jwt_secret')) {
            return response()->json(['error' => "L'éditeur en ligne n'est pas configuré sur ce serveur."], 503);
        }

        // Stable par version (jamais modifiée une fois archivée) — pas besoin
        // d'y mêler updated_at comme pour le document courant.
        $cle = substr(hash('sha256', "version-{$version->id}"), 0, 40);

        $config = [
            'document' => [
                'fileType' => $extension,
                'key' => $cle,
                'title' => $version->nom_fichier_original,
                'url' => URL::temporarySignedRoute('documents.versions.download', now()->addHours(4), ['document' => $document->id, 'versionId' => $version->id]),
                'permissions' => ['saveAs' => true],
            ],
            'documentType' => $documentType,
            'editorConfig' => [
                'mode' => 'edit',
                'callbackUrl' => \App\Support\Espaces::lien(url("/api/documents/{$document->id}/versions/{$version->id}/onlyoffice-callback")),
                'user' => [
                    'id' => (string) $utilisateur->id,
                    'name' => $utilisateur->nom,
                ],
                'lang' => 'fr',
                'customization' => ['autosave' => false],
            ],
        ];
        $config['token'] = JWT::encode($config, config('services.onlyoffice.jwt_secret'), 'HS256');

        return response()->json([
            'documentServerUrl' => rtrim(config('services.onlyoffice.url'), '/'),
            'config' => $config,
        ], 200);
    }

    /**
     * Rappel pour l'édition d'une ANCIENNE version (voir ouvrirEditionVersion())
     * — enregistre TOUJOURS le résultat comme une copie séparée, jamais en
     * remplaçant le document courant : modifier un cliché du passé ne doit
     * jamais silencieusement devenir "la" version actuelle du document.
     */
    public function callbackOnlyOfficeVersion(Request $request, DocumentArchive $document, int $versionId, DocumentStatusService $documentStatusService)
    {
        $secret = config('services.onlyoffice.jwt_secret');
        $jeton = $request->bearerToken() ?? $request->input('token');

        try {
            if (!$secret || !$jeton) {
                throw new \RuntimeException('Jeton manquant');
            }
            JWT::decode($jeton, new Key($secret, 'HS256'));
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => 1], 403);
        }

        $statut = (int) $request->input('status');

        if (in_array($statut, [2, 6], true) && $request->filled('url')) {
            try {
                $reponse = Http::timeout(30)->get($request->input('url'));
                if (!$reponse->ok()) {
                    throw new \RuntimeException('Téléchargement du fichier édité échoué');
                }

                $version = $document->versions()->where('id', $versionId)->first();
                $utilisateurId = (int) ($request->input('actions.0.userid') ?: $document->utilisateur_id);
                $editeur = Utilisateurs::find($utilisateurId) ?? $document->utilisateur;
                $titre = $version
                    ? "{$document->titre_document} (v{$version->numero_majeur}.{$version->numero_mineur})"
                    : null;

                if ($editeur) {
                    $this->creerCopieDocument($document, $reponse->body(), $editeur, $titre, $documentStatusService);
                }
            } catch (\Throwable $th) {
                report($th);
                return response()->json(['error' => 1], 200);
            }
        }

        return response()->json(['error' => 0], 200);
    }

    /**
     * Rappel appelé par le SERVEUR OnlyOffice lui-même (pas un navigateur
     * connecté) à chaque changement d'état d'une session d'édition — voir
     * ouvrirEditionWord(). Pas de middleware permission:xxx sur cette route
     * (routes/api.php) : c'est la signature JWT ci-dessous qui authentifie
     * l'appel, exactement comme OnlyOffice authentifie le nôtre à l'ouverture.
     * Doit TOUJOURS répondre {"error": 0} en cas de succès, quel que soit le
     * statut reçu — c'est le format que OnlyOffice attend, sans quoi il
     * considère l'appel en échec et réessaie indéfiniment.
     */
    public function callbackOnlyOffice(Request $request, DocumentArchive $document, DocumentStatusService $documentStatusService)
    {
        $secret = config('services.onlyoffice.jwt_secret');
        $jeton = $request->bearerToken() ?? $request->input('token');

        try {
            if (!$secret || !$jeton) {
                throw new \RuntimeException('Jeton manquant');
            }
            JWT::decode($jeton, new Key($secret, 'HS256'));
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => 1], 403);
        }

        $statut = (int) $request->input('status');

        // 2 = prêt à enregistrer (fermeture normale), 6 = enregistrement forcé
        // en cours d'édition — les autres statuts (1=en cours, 4=fermé sans
        // modification...) n'ont rien à sauvegarder.
        if (in_array($statut, [2, 6], true) && $request->filled('url')) {
            try {
                $reponse = Http::timeout(30)->get($request->input('url'));
                if (!$reponse->ok()) {
                    throw new \RuntimeException('Téléchargement du fichier édité échoué');
                }

                $utilisateurId = $document->verrouille_par_utilisateur_id ?? $document->utilisateur_id;

                // Si la personne qui édite n'est pas la propriétaire du
                // document (par ex. elle l'a trouvé dans un dossier partagé),
                // sa modification ne doit JAMAIS écraser l'original — elle
                // devient automatiquement sa propre copie, sans lui demander,
                // exactement comme "Enregistrer une copie sous..." mais posé
                // ici en comportement par défaut plutôt qu'un choix explicite.
                if ((int) $utilisateurId !== (int) $document->utilisateur_id) {
                    $editeur = Utilisateurs::find($utilisateurId);
                    if ($editeur) {
                        $this->creerCopieDocument($document, $reponse->body(), $editeur, null, $documentStatusService);
                    }
                    $document->update(['verrouille_par_utilisateur_id' => null, 'verrouille_le' => null]);
                } else {
                    $cheminTemp = tempnam(sys_get_temp_dir(), 'onlyoffice_');
                    file_put_contents($cheminTemp, $reponse->body());

                    $extension = strtolower(pathinfo($document->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION)) ?: 'docx';
                    $nomOriginal = pathinfo($document->nom_fichier_original ?? 'document', PATHINFO_FILENAME) . '.' . $extension;
                    $fichier = new UploadedFile($cheminTemp, $nomOriginal, null, null, true);

                    $this->remplacerFichier($document, $fichier, $utilisateurId, 'mineure');

                    @unlink($cheminTemp);
                }
            } catch (\Throwable $th) {
                report($th);
                // Le verrou reste posé si l'enregistrement échoue : mieux vaut
                // que la personne retente/contacte un admin plutôt que de
                // perdre silencieusement sa modification sans le savoir.
                return response()->json(['error' => 1], 200);
            }
        } elseif (in_array($statut, [4], true)) {
            // Fermé sans modification : relâche le verrou nous-mêmes, puisque
            // remplacerFichier() (qui le fait normalement) n'a pas eu lieu.
            $document->update(['verrouille_par_utilisateur_id' => null, 'verrouille_le' => null]);
        }

        return response()->json(['error' => 0], 200);
    }

    /**
     * "Enregistrer une copie sous..." depuis l'éditeur Word en ligne — voir
     * ouvrirEditionWord() (permissions.saveAs) et EditionWord.jsx
     * (évènement JS onRequestSaveAs, qui appelle cette route avec l'URL
     * fournie par OnlyOffice). Crée un TOUT NOUVEAU document (même dossier,
     * mêmes réglages de confidentialité/conservation que la source), sans
     * jamais toucher au document d'origine — contrairement à
     * callbackOnlyOffice() qui remplace le fichier en place.
     */
    public function enregistrerCopieWord(Request $request, DocumentArchive $document, DocumentStatusService $documentStatusService)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $validated = $request->validate([
            'url' => 'required|url',
            'titre' => 'nullable|string|max:255',
        ]);

        $utilisateur = auth('api')->user();

        try {
            $reponse = Http::timeout(30)->get($validated['url']);
            if (!$reponse->ok()) {
                throw new \RuntimeException('Téléchargement de la copie échoué');
            }

            $copie = $this->creerCopieDocument($document, $reponse->body(), $utilisateur, $validated['titre'] ?? null, $documentStatusService);

            return response()->json(['message' => 'Copie enregistrée avec succès.', 'document' => $copie], 201);
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => "L'enregistrement de la copie a échoué. Réessayez dans quelques instants."], 500);
        }
    }

    /**
     * Crée un nouveau document à partir du contenu édité d'un autre — mêmes
     * réglages (dossier, confidentialité, conservation) que la source, sans
     * jamais la modifier. Utilisée à la fois par enregistrerCopieWord()
     * ("Enregistrer une copie sous..." choisi explicitement dans l'éditeur)
     * et par callbackOnlyOffice() (bascule automatique quand la personne qui
     * édite n'est pas la propriétaire du document — voir ce commentaire
     * plus bas pour le pourquoi).
     */
    private function creerCopieDocument(DocumentArchive $document, string $contenu, Utilisateurs $utilisateur, ?string $titre, DocumentStatusService $documentStatusService): DocumentArchive
    {
        $extension = strtolower(pathinfo($document->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION)) ?: 'docx';
        $titre = trim($titre ?? '') ?: ($document->titre_document . ' (copie)');
        $dossier = "categorie_{$document->categorie_id}/type_{$document->type_document_id}";
        $chemin = $dossier . '/' . uniqid('copie_') . '_' . $titre . '.' . $extension;

        Storage::disk(config('filesystems.document_disk'))->makeDirectory($dossier);
        Storage::disk(config('filesystems.document_disk'))->put($chemin, $contenu);

        return DB::transaction(function () use ($document, $contenu, $utilisateur, $titre, $extension, $chemin, $documentStatusService) {
            $copie = DocumentArchive::create([
                'utilisateur_id' => $utilisateur->id,
                'personnel_concerne_id' => $document->personnel_concerne_id,
                'nom_personne_concernee' => $document->nom_personne_concernee,
                'categorie_id' => $document->categorie_id,
                'type_document_id' => $document->type_document_id,
                'titre_document' => $titre,
                'auteur' => $utilisateur->nom,
                'resume' => $document->resume,
                'code_reference' => $document->code_reference . '-copie-' . now()->format('His'),
                'duree_conservation_annees' => $document->duree_conservation_annees,
                'niveau_confidentialite' => $document->niveau_confidentialite,
                'nom_fichier_original' => $titre . '.' . $extension,
                'chemin_stockage_serveur' => $chemin,
                'format_mime' => \Symfony\Component\Mime\MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? 'application/octet-stream',
                'taille' => strlen($contenu),
                'checksum_sha256' => hash('sha256', $contenu),
                'file_create_date' => now()->toDateString(),
                'status_doc' => StatutDocument::SOUMIS->value,
            ]);

            HistoriqueStatut::create([
                'document_archive_id' => $copie->id,
                'utilisateur_id' => $utilisateur->id,
                'ancien_statut' => null,
                'nouveau_statut' => StatutDocument::SOUMIS->value,
                'date_changement' => now(),
                'motif_changement' => "Copie enregistrée depuis l'édition de « {$document->titre_document} »",
            ]);

            $documentStatusService->notifierValidateurs($copie, null, null, false);
            broadcast(new DocumentStatutMisAJour($copie));

            return $copie;
        });
    }

    public function downloadVersion(DocumentArchive $document, int $versionId)
    {
        $version = $document->versions()->where('id', $versionId)->firstOrFail();

        return response(Storage::disk(config('filesystems.document_disk'))->get($version->chemin_stockage_serveur))
            ->header('Content-Type', $version->format_mime ?? 'application/octet-stream')
            ->header('Content-Disposition', 'attachment; filename="' . $version->nom_fichier_original . '"');
    }

    public function update(Request $request, int $doc_id)
    {
        $validatedData = $request->validate([
            'category_id' => 'required|integer|exists:categorie_documents,id',
            'type_document_id' => [
                'nullable',
                'integer',
                Rule::exists('type_documents', 'id')->where('categorie_id', $request->input('category_id')),
            ],
            'titre' => 'required|string|max:255',
            'auteur' => 'required|string|max:255',
            'resume' => 'nullable|string',
            'reference' => 'required|string|max:255',
            'personnel_concerne_id' => 'nullable|integer|exists:personnels,id',
            'nom_personne_concernee' => 'nullable|string|max:255',
            // Champs propres à un courrier (voir CourrierForm.jsx) — absents
            // pour tout autre document, auquel cas ils restent tels quels
            // (voir $request->has(...) plus bas, même garde que
            // personnel_concerne_id juste au-dessus).
            'objet' => 'nullable|string|max:100',
            'type_envoi' => 'nullable|string|max:100',
            'numero_recommande' => 'nullable|string|max:255',
            'nombre_documents' => 'nullable|integer|min:0',
            'date_envoi' => 'nullable|date',
            'date_reception' => 'nullable|date',
            'expediteur_nom' => 'nullable|string|max:255',
            'expediteur_adresse' => 'nullable|string|max:255',
            'destinataire_nom' => 'nullable|string|max:255',
            'destinataire_adresse' => 'nullable|string|max:255',
            'montant' => 'nullable|numeric|min:0',
            'etat_courrier' => 'nullable|string|in:En attente,Enregistré,Déclaré,Déposé,Contesté,Répondu,N/C',
            'deadline_courrier' => 'nullable|date',
        ]);

        try {
            $document = DocumentArchive::findOrFail($doc_id);
            $utilisateurCourant = auth('api')->user();

            if (!$this->documentEstVisiblePar($document, $utilisateurCourant)) {
                return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
            }

            if (!$this->peutGererDocument($document, $utilisateurCourant)) {
                return response()->json(['error' => "Vous n'avez pas le droit de modifier ce document."], 403);
            }

            $nouveauTypeId = $validatedData['type_document_id'] ?? $document->type_document_id;
            $seDeplace = (int) $document->categorie_id !== (int) $validatedData['category_id']
                || (int) $document->type_document_id !== (int) $nouveauTypeId;

            if ($seDeplace && !$utilisateurCourant->estCompteDepot()) {
                $categorieSource = CategorieDocument::find($document->categorie_id);
                $categorieCible = CategorieDocument::find($validatedData['category_id']);
                if ($categorieSource?->estVerrouille() || $categorieCible?->estVerrouille()) {
                    return response()->json(['error' => 'Le dossier de départ ou de destination est verrouillé — déverrouillez-le avant de déplacer ce document.'], 423);
                }
            }

            $donneesMaj = [
                'categorie_id' => $validatedData['category_id'],
                'type_document_id' => $validatedData['type_document_id'] ?? $document->type_document_id,
                'titre_document' => $validatedData['titre'],
                'auteur' => $validatedData['auteur'],
                'resume' => $validatedData['resume'] ?? '',
                'code_reference' => $validatedData['reference'],
            ];
            // Champ retiré du formulaire de modification (redondant avec "Prévenir") —
            // on ne le touche que si explicitement envoyé, pour ne pas écraser la
            // valeur déterminée à l'archivage à chaque renommage.
            if ($request->has('personnel_concerne_id') || $request->has('nom_personne_concernee')) {
                $donneesMaj['personnel_concerne_id'] = $validatedData['personnel_concerne_id'] ?? null;
                $donneesMaj['nom_personne_concernee'] = empty($validatedData['personnel_concerne_id']) ? ($validatedData['nom_personne_concernee'] ?? null) : null;
            }
            // Un courrier envoie systématiquement 'objet' (voir CourrierForm.jsx,
            // même en edition) — sert de marqueur pour ne toucher ces colonnes
            // que sur un courrier, jamais sur un document classique.
            if ($request->has('objet')) {
                $donneesMaj = array_merge($donneesMaj, [
                    'objet' => $validatedData['objet'] ?? null,
                    'type_envoi' => $validatedData['type_envoi'] ?? null,
                    'numero_recommande' => $validatedData['numero_recommande'] ?? null,
                    'nombre_documents' => $validatedData['nombre_documents'] ?? null,
                    'date_envoi' => $validatedData['date_envoi'] ?? null,
                    'date_reception' => $validatedData['date_reception'] ?? null,
                    'expediteur_nom' => $validatedData['expediteur_nom'] ?? null,
                    'expediteur_adresse' => $validatedData['expediteur_adresse'] ?? null,
                    'destinataire_nom' => $validatedData['destinataire_nom'] ?? null,
                    'destinataire_adresse' => $validatedData['destinataire_adresse'] ?? null,
                    'montant' => $validatedData['montant'] ?? null,
                    'etat_courrier' => $validatedData['etat_courrier'] ?? null,
                    'deadline_courrier' => $validatedData['deadline_courrier'] ?? null,
                ]);

                // La référence d'un courrier porte le mois de sa date (envoi
                // pour un sortant, réception pour un entrant) : si la date
                // corrigée tombe dans un autre mois, on lui donne un nouveau
                // numéro dans le bon mois plutôt que de garder une référence
                // fausse (retour utilisateur 2026-11-10 : courriers de
                // novembre restés en CRS-2610xx après correction de la date).
                if ($document->sens_courrier) {
                    $nouvelleDate = $document->sens_courrier === 'entrant'
                        ? $donneesMaj['date_reception']
                        : $donneesMaj['date_envoi'];
                    if (CourrierCompteur::referenceDecalee($document->code_reference, $nouvelleDate)) {
                        $ancienneReference = $document->code_reference;
                        $donneesMaj['code_reference'] = CourrierCompteur::genererReference($document->sens_courrier, $nouvelleDate);
                        // Le titre reprend la référence quand l'objet est vide
                        // (voir CourrierForm.jsx) — on le garde cohérent.
                        $donneesMaj['titre_document'] = str_replace($ancienneReference, $donneesMaj['code_reference'], $donneesMaj['titre_document']);
                    }
                }
            }
            $document->update($donneesMaj);
            // Prévient qui a la liste du dossier (source et/ou destination) déjà
            // ouverte — un renommage ou un déplacement ne passe par aucune des
            // deux autres diffusions existantes (ni transition de statut, ni
            // suppression).
            broadcast(new DocumentModifie($document->id));

            return response()->json($document, 200);
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => 'La mise à jour a échoué. Réessayez dans quelques instants.'], 500);
        }
    }

    /**
     * Envoie le document à la corbeille (suppression douce) : le fichier reste sur le
     * disque tant que le document n'est pas définitivement purgé, pour permettre une
     * restauration.
     */
    public function destroy(int $doc_id)
    {
        try {
            DB::beginTransaction();
            $document = DocumentArchive::findOrFail($doc_id);
            $utilisateurCourant = auth('api')->user();

            if (!$this->documentEstVisiblePar($document, $utilisateurCourant)) {
                DB::rollback();
                return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
            }

            if (!$this->peutGererDocument($document, $utilisateurCourant)) {
                DB::rollback();
                return response()->json(['error' => "Vous n'avez pas le droit de supprimer ce document."], 403);
            }

            $document->supprime_par_id = $utilisateurCourant->id;
            $document->save();
            $document->delete();
            DB::commit();
            // Prévient quiconque a déjà la fiche ouverte (voir DocumentStatutMisAJour,
            // même principe pour les changements de statut) — sans ça, la page restait
            // affichée normalement, boutons actifs compris, sur un document qui n'existe
            // plus.
            broadcast(new DocumentSupprime($document->id));
            return response()->json(['message' => 'Document envoyé à la corbeille'], 200);
        } catch (\Throwable $th) {
            DB::rollback();
            report($th);
            return response()->json(['error' => "La suppression a échoué. Réessayez dans quelques instants."], 500);
        }
    }

    /**
     * Liste des documents dans la corbeille — strictement ceux que
     * l'utilisateur connecté a lui-même supprimés (voir supprime_par_id),
     * y compris pour les administrateurs : chacun ne voit que ce qu'il a
     * supprimé, jamais ce que d'autres ont supprimé.
     */
    public function trash()
    {
        $user = auth('api')->user();
        $query = DocumentArchive::onlyTrashed()
            ->with('utilisateur', 'categorieDocument', 'typeDocument', 'personnelConcerne', 'supprimePar')
            ->where('supprime_par_id', $user->id)
            ->orderByDesc('deleted_at');

        return response()->json($query->get(), 200);
    }

    /**
     * Restaure un document depuis la corbeille — même règle de visibilité que
     * trash()/destroy(), pas seulement son propre document d'origine.
     */
    public function restore(int $doc_id)
    {
        try {
            $document = DocumentArchive::onlyTrashed()->findOrFail($doc_id);
            $utilisateurCourant = auth('api')->user();

            // Seul l'auteur de la suppression peut restaurer — même règle
            // que trash() : chacun ne voit/gère que ce qu'il a lui-même
            // supprimé.
            if ($document->supprime_par_id !== $utilisateurCourant->id) {
                return response()->json(['error' => "Vous n'avez pas le droit de restaurer ce document."], 403);
            }

            $document->restore();
            broadcast(new DocumentModifie($document->id));
            return response()->json($document, 200);
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => "La restauration a échoué. Réessayez dans quelques instants."], 500);
        }
    }

    /**
     * Supprime définitivement un document de la corbeille (fichier +
     * enregistrement) — même règle que trash()/restore() : réservé à
     * l'auteur de la suppression.
     */
    public function forceDestroy(int $doc_id)
    {
        try {
            DB::beginTransaction();
            $document = DocumentArchive::onlyTrashed()->findOrFail($doc_id);
            $utilisateurCourant = auth('api')->user();

            if ($document->supprime_par_id !== $utilisateurCourant->id) {
                DB::rollback();
                return response()->json(['error' => "Vous n'avez pas le droit de supprimer définitivement ce document."], 403);
            }

            if ($document->chemin_stockage_serveur) {
                Storage::disk(config('filesystems.document_disk'))->delete($document->chemin_stockage_serveur);
            }

            $document->forceDelete();
            DB::commit();
            return response()->json(['message' => 'Document supprimé définitivement'], 200);
        } catch (\Throwable $th) {
            DB::rollback();
            report($th);
            return response()->json(['error' => "La suppression définitive a échoué. Réessayez dans quelques instants."], 500);
        }
    }

    /**
     * Documents qui méritent une attention proche : en attente de validation depuis
     * plus de 7 jours, ou dont la durée de conservation arrive à échéance dans moins
     * de 90 jours (ou déjà dépassée). Limité à 5 de chaque pour rester un aperçu, pas
     * une liste exhaustive.
     */
    public function aTraiter()
    {
        $user = auth('api')->user();
        $seuilAttente = now()->subDays(7);
        $dernierChangement = HistoriqueStatut::selectRaw('document_archive_id, MAX(date_changement) as derniere_date')
            ->where('type_evenement', 'statut')
            ->groupBy('document_archive_id');

        $enAttenteQuery = DocumentArchive::query()
            ->whereIn('status_doc', [
                StatutDocument::SOUMIS->value,
                StatutDocument::TRANSMIS_AU_SERVICE->value,
                StatutDocument::EN_COURS_DE_TRAITEMENT->value,
            ])
            ->joinSub($dernierChangement, 'derniers', function ($join) {
                $join->on('document_archives.id', '=', 'derniers.document_archive_id');
            })
            ->where('derniers.derniere_date', '<=', $seuilAttente);
        $this->restreindreParVisibilite($enAttenteQuery, $user);
        $enAttente = $enAttenteQuery
            ->orderBy('derniers.derniere_date')
            ->limit(5)
            ->get(['document_archives.*', 'derniers.derniere_date']);

        $seuilPurge = now()->addDays(90);
        $aPurgerQuery = DocumentArchive::query()
            ->whereIn('status_doc', [StatutDocument::ARCHIVE->value, StatutDocument::EXPIRE_A_PURGER->value])
            ->whereNotNull('date_archivage')
            ->whereNotNull('duree_conservation_annees')
            ->whereRaw('DATE_ADD(date_archivage, INTERVAL duree_conservation_annees YEAR) <= ?', [$seuilPurge]);
        $this->restreindreParVisibilite($aPurgerQuery, $user);
        $aPurger = $aPurgerQuery
            ->orderByRaw('DATE_ADD(date_archivage, INTERVAL duree_conservation_annees YEAR) ASC')
            ->limit(5)
            ->get();

        // Échéance de traitement posée manuellement à l'archivage (voir store(),
        // champ delai_jours) — approchée (3 jours) ou déjà dépassée, sur un
        // document pas encore validé.
        $echeanceQuery = DocumentArchive::query()
            ->whereNotNull('echeance_traitement_le')
            ->whereIn('status_doc', [
                StatutDocument::SOUMIS->value,
                StatutDocument::TRANSMIS_AU_SERVICE->value,
                StatutDocument::EN_COURS_DE_TRAITEMENT->value,
            ])
            ->where('echeance_traitement_le', '<=', now()->addDays(3));
        $this->restreindreParVisibilite($echeanceQuery, $user);
        $echeanceProche = $echeanceQuery->orderBy('echeance_traitement_le')->limit(5)->get();

        return response()->json([
            'en_attente' => $enAttente->map(fn ($d) => [
                'id' => $d->id,
                'titre' => $d->titre_document,
                'extension' => pathinfo($d->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION),
                'statut' => $d->status_doc,
                'depuis' => $d->derniere_date,
            ]),
            'a_purger' => $aPurger->map(fn ($d) => [
                'id' => $d->id,
                'titre' => $d->titre_document,
                'extension' => pathinfo($d->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION),
                'echeance' => \Carbon\Carbon::parse($d->date_archivage)->addYears((int) $d->duree_conservation_annees)->toDateString(),
            ]),
            'echeance_traitement' => $echeanceProche->map(fn ($d) => [
                'id' => $d->id,
                'titre' => $d->titre_document,
                'extension' => pathinfo($d->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION),
                'echeance' => $d->echeance_traitement_le?->toDateString(),
                'depassee' => $d->echeance_traitement_le && $d->echeance_traitement_le->isPast(),
            ]),
        ], 200);
    }

    /**
     * La liste COMPLÈTE de ce que compte « N à traiter » pour les documents —
     * famille « Documents » de la page « À traiter ». Le périmètre et la règle
     * « en retard » sont dans DocumentsATraiter (partagés avec les compteurs) ;
     * le panneau de l'accueil (aTraiter) n'en montre que 5 par catégorie.
     *
     * `filtre` : tous | retard | attente | rejetes | jamais (jamais relancé) |
     * relance (déjà relancé). Les compteurs et la liste des dossiers portent
     * sur tout le périmètre, pas sur la recherche en cours : ils servent à
     * choisir, pas à décrire le résultat.
     */
    public function aTraiterListe(Request $request, \App\Services\DocumentsATraiter $perimetre)
    {
        $valide = $request->validate([
            'filtre' => 'nullable|in:tous,retard,attente,rejetes,jamais,relance',
            'q' => 'nullable|string|max:120',
            'dossier' => 'nullable|integer|min:1',
            // « ancien » / « recent » : anciens noms, gardés ; sinon une colonne + un sens.
            'tri' => 'nullable|in:ancien,recent,h,titre,statut,ech,auteur',
            'sens' => 'nullable|in:asc,desc',
            'mien' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
        ]);

        $user = auth('api')->user();
        $filtre = $valide['filtre'] ?? 'tous';
        $depuisSql = \App\Services\DocumentsATraiter::DEPUIS_SQL;
        $seuilAttente = now()->subDays(\App\Services\DocumentsATraiter::JOURS_ATTENTE_RETARD);
        $enAttente = $perimetre->enAttente();

        $compteurs = $perimetre->compteurs($user);

        $parDossier = $perimetre->perimetre($user)
            ->select('document_archives.categorie_id', DB::raw('count(*) as total'))
            ->groupBy('document_archives.categorie_id')
            ->pluck('total', 'categorie_id');
        $dossiers = CategorieDocument::whereIn('id', $parDossier->keys())
            ->get(['id', 'libelle_cat', 'libelle_cat_en'])
            ->map(fn ($c) => ['id' => $c->id, 'nom' => $c->libelle_cat, 'nom_en' => $c->libelle_cat_en, 'total' => (int) $parDossier[$c->id]])
            ->sortBy('nom', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $liste = $perimetre->perimetre($user);
        match ($filtre) {
            'retard' => $liste->where($perimetre->enRetard()),
            'attente' => $liste->whereIn('document_archives.status_doc', $enAttente),
            'rejetes' => $liste->whereIn('document_archives.status_doc', $perimetre->rejetes()),
            'jamais' => $liste->whereIn('document_archives.status_doc', $enAttente)->where(fn ($q) => $perimetre->jamaisRelance($q)),
            'relance' => $liste->whereIn('document_archives.status_doc', $enAttente)->where(fn ($q) => $perimetre->dejaRelance($q)),
            default => null,
        };
        if (!empty($valide['dossier'])) {
            $liste->where('document_archives.categorie_id', $valide['dossier']);
        }
        if (!empty($valide['mien'])) {
            $perimetre->concerne($liste, $user);
        }
        // Chaque mot doit se retrouver quelque part (titre, auteur, référence,
        // dossier, type) : « facture dupont » trouve un titre qui contient les deux.
        foreach (preg_split('/\s+/', trim((string) ($valide['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $mot) {
            $like = '%' . addcslashes($mot, '%_\\') . '%';
            $liste->where(function ($w) use ($like) {
                $w->where('document_archives.titre_document', 'like', $like)
                    ->orWhere('document_archives.auteur', 'like', $like)
                    ->orWhere('document_archives.code_reference', 'like', $like)
                    ->orWhereHas('categorieDocument', fn ($c) => $c->where('libelle_cat', 'like', $like))
                    ->orWhereHas('typeDocument', fn ($t) => $t->where('libelle', 'like', $like));
            });
        }

        // Tri : « h » = depuis combien de temps — le plus ancien dépôt (date la
        // plus petite) est celui qui attend le plus longtemps.
        $tri = $valide['tri'] ?? 'ancien';
        $sens = $valide['sens'] ?? null;
        if ($tri === 'ancien') {
            [$tri, $sens] = ['h', 'desc'];
        } elseif ($tri === 'recent') {
            [$tri, $sens] = ['h', 'asc'];
        }
        $sens ??= $tri === 'h' ? 'desc' : 'asc';
        $dir = $sens === 'asc' ? 'asc' : 'desc';
        match ($tri) {
            'titre' => $liste->orderBy('document_archives.titre_document', $dir),
            'statut' => $liste->orderBy('document_archives.status_doc', $dir),
            'auteur' => $liste->orderBy('document_archives.auteur', $dir),
            'ech' => $liste->orderByRaw('(document_archives.echeance_traitement_le IS NULL) asc')->orderBy('document_archives.echeance_traitement_le', $dir),
            default => $liste->orderByRaw($depuisSql . ($dir === 'desc' ? ' asc' : ' desc')),
        };

        $page = $liste
            ->with(['categorieDocument:id,libelle_cat,libelle_cat_en,service_metier_id', 'categorieDocument.serviceMetier:id,nom_service', 'typeDocument:id,libelle,libelle_en'])
            ->select('document_archives.*', DB::raw("{$depuisSql} as depuis"))
            ->orderBy('document_archives.id')
            ->paginate(20, ['*'], 'page', (int) ($valide['page'] ?? 1));

        $relances = \App\Services\JournalRelances::pour('document', $page->getCollection());

        $documents = $page->getCollection()->map(function ($d) use ($enAttente, $seuilAttente, $relances) {
            $depuis = \Carbon\Carbon::parse($d->depuis);
            $statut = $d->status_doc instanceof \BackedEnum ? $d->status_doc->value : $d->status_doc;
            $attente = in_array($statut, $enAttente, true);
            $echeance = $d->echeance_traitement_le;
            $delaiDepasse = $attente && $echeance && $echeance->lt(now()->startOfDay());
            $heures = max(0, (int) $depuis->diffInHours(now()));

            return [
                'id' => $d->id,
                'famille' => 'documents',
                // Un courrier est aussi un document (il suit le même circuit de statuts) :
                // il apparaît ici ET dans l'onglet Courriers — le repère évite la confusion.
                'courrier' => !empty($d->sens_courrier),
                'titre' => $d->titre_document,
                'extension' => pathinfo($d->chemin_stockage_serveur ?? $d->nom_fichier_original ?? '', PATHINFO_EXTENSION),
                'auteur' => $d->auteur,
                'statut' => $statut,
                'attente' => $attente,
                'heures' => $heures,
                'jours' => intdiv($heures, 24),
                'depuis' => $depuis->toIso8601String(),
                'echeance' => $echeance?->toDateString(),
                'delai_depasse' => (bool) $delaiDepasse,
                'en_retard' => $attente && ($depuis->lte($seuilAttente) || $delaiDepasse),
                'dossier' => $d->categorieDocument ? ['nom' => $d->categorieDocument->libelle_cat, 'nom_en' => $d->categorieDocument->libelle_cat_en] : null,
                'type' => $d->typeDocument ? ['nom' => $d->typeDocument->libelle, 'nom_en' => $d->typeDocument->libelle_en] : null,
                // Qui doit valider : le service propriétaire du dossier.
                'service' => $d->categorieDocument?->serviceMetier?->nom_service,
                'relances' => $relances[$d->id] ?? [],
            ];
        });

        return response()->json([
            'documents' => $documents,
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'total_resultats' => $page->total(),
            'par_page' => $page->perPage(),
            'compteurs' => $compteurs,
            'dossiers' => $dossiers,
        ], 200);
    }

    public function transition(Request $request, DocumentArchive $document, DocumentStatusService $service)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }
        if (!$service->peutValider($document, $utilisateur)) {
            return response()->json(['error' => "Ce document n'appartient pas à votre service — vous pouvez le consulter, mais pas le traiter."], 403);
        }

        $validated = $request->validate([
            'nouveau_statut' => 'required|string',
            'motif' => 'nullable|string',
        ]);

        try {
            $document = $service->transitionTo($document, $validated['nouveau_statut'], $validated['motif'] ?? null);
            return response()->json($document, 200);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * Résout un courrier entrant (voir CourrierForm.jsx) : les états "finaux"
     * (Payé/Prélèvement/Traité — distincts des états "en cours" proposés à la
     * saisie du formulaire) valent traitement terminé, donc on archive le
     * document dans la foulée exactement comme "Validé et traité" le ferait
     * pour un document classique, plutôt que de laisser deux actions séparées
     * à faire à la main.
     */
    public function resoudreCourrier(Request $request, DocumentArchive $document, DocumentStatusService $service)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        // Restriction volontairement plus étroite que peutValider() (qui
        // autoriserait tout éditeur du service propriétaire) : le traitement
        // d'un courrier reste réservé aux Administrateurs et aux rôles ayant
        // la permission dédiée traiter_courrier (Comptabilité/Paie par
        // défaut, voir RoleSeeder — gérable depuis "Gérer les permissions"
        // sans toucher au code, par ex. pour l'ouvrir à un Responsable Secteur).
        $autorise = $utilisateur->estAdministrateur() || $utilisateur->hasPermission('traiter_courrier');
        if (!$autorise) {
            return response()->json(['error' => "Seuls les administrateurs et le personnel Comptabilité/Paie peuvent traiter un courrier."], 403);
        }

        $validated = $request->validate([
            'etat_courrier' => 'required|string|in:Payé,Prélèvement,Traité',
            'motif' => 'nullable|string',
            // La preuve du traitement se verse au moment du traitement : sans
            // ça, le justificatif de paiement d'un courrier finissait dans un
            // mail ou sur un bureau, jamais dans le dossier. 10 Mo par
            // fichier, la limite annoncée à la personne qui joint le fichier.
            'pieces_jointes' => 'nullable|array|max:10',
            'pieces_jointes.*' => 'file|extensions:pdf,doc,docx,odt,xls,xlsx,ods,csv,jpg,jpeg,png,webp|max:10240',
            // Un type par pièce, dans le même ordre que les fichiers.
            'types_pieces' => 'nullable|array',
            'types_pieces.*' => ['nullable', 'string', Rule::in(DocumentPieceJointe::TYPES)],
        ]);

        try {
            DB::beginTransaction();
            // Les pièces d'abord : si la transition de statut échoue, le
            // rollback les retire de la base, et on ne garde pas un courrier
            // non traité avec des justificatifs de traitement accrochés.
            $this->enregistrerPiecesJointes($request, $document, $validated['types_pieces'] ?? []);
            $document->update(['etat_courrier' => $validated['etat_courrier']]);
            $document = $service->transitionTo($document, 'VALIDE_ET_TRAITE', $validated['motif'] ?? null);
            DB::commit();
            return response()->json($document->loadCount('piecesJointes'), 200);
        } catch (InvalidArgumentException $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Enregistre des pièces jointes supplémentaires sur un document DÉJÀ
     * archivé (traitement d'un courrier), à côté du fichier principal.
     *
     * Le nom de fichier porte l'horodatage : les pièces déposées à
     * l'archivage s'appellent « <id>_piece_1 » (voir store()), et sans ce
     * préfixe de date une pièce ajoutée plus tard écraserait silencieusement
     * la première sur le disque.
     *
     * Les fichiers écrits ne sont pas couverts par la transaction : un
     * rollback retire la ligne, pas le fichier. Un fichier orphelin ne gêne
     * personne — une ligne qui pointe vers rien, oui.
     */
    private function enregistrerPiecesJointes(Request $request, DocumentArchive $document, array $types): int
    {
        if (!$request->hasFile('pieces_jointes')) {
            return 0;
        }

        $disque = Storage::disk(config('filesystems.document_disk'));
        $dossier = "categorie_{$document->categorie_id}/type_{$document->type_document_id}";
        $disque->makeDirectory($dossier);
        $horodatage = now()->format('YmdHis');
        $enregistrees = 0;

        foreach ($request->file('pieces_jointes') as $index => $piece) {
            $extension = strtolower($piece->getClientOriginalExtension());
            $chemin = "{$dossier}/{$document->id}_piece_{$horodatage}_" . ($index + 1) . ".{$extension}";
            $disque->put($chemin, file_get_contents($piece->getRealPath()));

            $type = $types[$index] ?? null;
            DocumentPieceJointe::create([
                'document_archive_id' => $document->id,
                'nom_fichier_original' => $piece->getClientOriginalName(),
                'type_piece' => in_array($type, DocumentPieceJointe::TYPES, true) ? $type : 'autre',
                'ajoute_par_utilisateur_id' => auth('api')->id(),
                'chemin_stockage_serveur' => $chemin,
                'format_mime' => \Symfony\Component\Mime\MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? $piece->getMimeType(),
                'taille' => $piece->getSize(),
            ]);
            $enregistrees++;
        }

        return $enregistrees;
    }

    /**
     * Relance manuelle d'un courrier entrant "En attente" — mêmes
     * destinataires (service Administratif + Administrateurs) et même
     * notification que le rappel automatique (voir la commande planifiée
     * courriers:relancer), mais déclenchée à la demande depuis le registre
     * plutôt que d'attendre la deadline/les 7 jours. N'affecte pas
     * rappel_courrier_envoye_le : une relance manuelle ne doit pas empêcher
     * le rappel automatique de partir normalement plus tard.
     */
    public function relancerCourrier(DocumentArchive $document)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $autorise = $utilisateur->estAdministrateur() || $utilisateur->hasPermission('traiter_courrier');
        if (!$autorise) {
            return response()->json(['error' => "Seuls les administrateurs et le personnel Comptabilité/Paie peuvent relancer un courrier."], 403);
        }

        if ($document->sens_courrier !== 'entrant' || $document->etat_courrier !== 'En attente') {
            return response()->json(['error' => "Ce courrier n'est plus en attente."], 422);
        }

        // Même règle que la relance automatique (« courrier », voir
        // config/notifications_destinataires.php) ; pas à celui qui relance.
        $deadlineDepassee = (bool) ($document->deadline_courrier && $document->deadline_courrier->isPast());
        $destinataires = app(\App\Services\DestinatairesNotification::class);
        $nombre = $destinataires->envoyer(
            'courrier',
            $destinataires->contexteCourrier($document),
            fn () => new CourrierRappelNotification($document, $deadlineDepassee),
            exclusIds: [$utilisateur->id],
        );
        \App\Services\JournalRelances::enregistrer($document, \App\Models\RelanceTraitement::MODE_MANUELLE, $utilisateur->id, $nombre);

        return response()->json(['message' => 'Rappel envoyé', 'destinataires' => $nombre], 200);
    }

    /**
     * Dossier unique d'une personne (bénéficiaire, intervenant ou salarié,
     * peu importe son rôle — identifiée par Personnels.id comme partout
     * ailleurs où "personne concernée" existe déjà) : regroupe en une seule
     * chronologie les documents, appels et PAI qui la concernent, au lieu de
     * devoir chercher dans chaque registre séparément, voir
     * DossierPersonneContext.jsx.
     *
     * Plus aucune limite par source (il y en avait une de 50, puis 30
     * événements affichés) : retour utilisateur, le volet "ne donne pas
     * toutes les actions depuis la création de l'application". Le volet
     * affiche par tranches, mais reçoit tout.
     *
     * `actions` = ce que la personne a fait elle-même (documents créés,
     * statuts changés, consultations, appels saisis ou traités), même
     * contenu que le fil global d'ActiviteController filtré sur elle — et
     * donc réservé au même droit (consulter_archives), le reste du dossier
     * restant ouvert à tout le personnel comme avant.
     */
    public function dossierPersonne(Personnels $personnel)
    {
        $user = auth('api')->user();

        $documentsQuery = DocumentArchive::where('personnel_concerne_id', $personnel->id);
        $this->restreindreParVisibilite($documentsQuery, $user);
        $documents = $documentsQuery->orderByDesc('created_at')->get();

        $appels = AppelTelephonique::where(function ($q) use ($personnel) {
            $q->where('personnel_concerne_id', $personnel->id)
                ->orWhereJsonContains('personnels_concernes_ids', $personnel->id);
        })->orderByDesc('date_appel')->get();

        $paiDossiers = PaiDossier::where('personnel_concerne_id', $personnel->id)
            ->orderByDesc('date_ouverture')
            ->get();

        $paiObjectifs = PaiObjectif::whereHas('dossier', function ($q) use ($personnel) {
            $q->where('personnel_concerne_id', $personnel->id);
        })->where('fait', true)->orderByDesc('date_realisation')->get();

        $evenements = collect()
            ->concat($documents->map(fn ($d) => [
                'type' => $d->sens_courrier ? 'courrier' : 'document',
                'titre' => $d->titre_document,
                'date' => $d->created_at,
                'meta' => $d->sens_courrier ? ($d->etat_courrier ?? '—') : ($d->objet ?? ''),
                'lien' => "/view/{$d->id}/" . pathinfo($d->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION),
            ]))
            ->concat($appels->map(fn ($a) => [
                'type' => 'appel',
                'titre' => $a->objet ?: $a->message,
                'date' => $a->date_appel,
                'meta' => $a->action ?? '—',
                'lien' => "/appels?appel={$a->id}",
            ]))
            ->concat($paiDossiers->map(fn ($p) => [
                'type' => 'pai',
                'titre' => "PAI — {$p->titre}",
                'date' => $p->date_ouverture,
                'meta' => $p->estCloture() ? 'Clôturé' : 'Ouvert',
                'lien' => "/pai/{$p->id}",
            ]))
            ->concat($paiObjectifs->map(fn ($o) => [
                'type' => 'pai',
                'titre' => $o->description,
                'date' => $o->date_realisation,
                'meta' => 'Fait',
                'lien' => "/pai/{$o->pai_dossier_id}",
            ]))
            ->filter(fn ($e) => $e['date'] !== null)
            ->sortByDesc(fn ($e) => \Carbon\Carbon::parse($e['date'])->getTimestamp())
            ->values();

        $peutVoirActions = $user->estAdministrateur() || $user->hasPermission('consulter_archives');
        $actions = $peutVoirActions && $personnel->utilisateur_id
            ? $this->actionsDeUtilisateur($personnel->utilisateur_id)
            : null;

        return response()->json([
            'personnel' => $personnel->load('user.roles', 'bureau'),
            'totaux' => [
                'documents' => $documents->count(),
                'pai' => $paiDossiers->count(),
                'courriers' => $documents->where('sens_courrier', '!=', null)->count(),
                'appels' => $appels->count(),
            ],
            'evenements' => $evenements,
            'actions' => $actions,
        ], 200);
    }

    /**
     * Tout ce qu'un compte a fait depuis la création de l'application, du
     * plus récent au plus ancien — voir dossierPersonne().
     */
    private function actionsDeUtilisateur(int $utilisateurId): \Illuminate\Support\Collection
    {
        $lienDocument = fn ($doc) => $doc
            ? "/view/{$doc->id}/" . pathinfo($doc->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION)
            : null;

        $statuts = HistoriqueStatut::with('documentArchive:id,titre_document,chemin_stockage_serveur')
            ->where('utilisateur_id', $utilisateurId)
            ->get()
            ->map(fn ($h) => [
                'type' => $h->ancien_statut ? 'statut' : 'creation',
                'date' => $h->date_changement,
                'titre' => $h->documentArchive?->titre_document,
                'meta' => $h->ancien_statut
                    ? sprintf(
                        '%s → %s',
                        StatutDocument::tryFrom($h->ancien_statut)?->libelle() ?? $h->ancien_statut,
                        StatutDocument::tryFrom($h->nouveau_statut)?->libelle() ?? $h->nouveau_statut
                    )
                    : null,
                'lien' => $lienDocument($h->documentArchive),
            ]);

        $consultations = Consultation::where('utilisateur_id', $utilisateurId)->get(['document_id', 'created_at']);
        $docsConsultes = DocumentArchive::whereIn('id', $consultations->pluck('document_id')->unique())
            ->get(['id', 'titre_document', 'chemin_stockage_serveur'])
            ->keyBy('id');
        $consultations = $consultations->map(fn ($c) => [
            'type' => 'consultation',
            'date' => $c->created_at,
            'titre' => $docsConsultes->get($c->document_id)?->titre_document,
            'meta' => null,
            'lien' => $lienDocument($docsConsultes->get($c->document_id)),
        ]);

        $appelsSaisis = AppelTelephonique::where('utilisateur_id', $utilisateurId)
            ->get(['id', 'appelant_nom', 'objet', 'created_at'])
            ->map(fn ($a) => [
                'type' => 'appel_saisi',
                'date' => $a->created_at,
                'titre' => $a->objet ?: $a->appelant_nom,
                'meta' => $a->appelant_nom,
                'lien' => "/appels?appel={$a->id}",
            ]);

        $appelsTraites = AppelTelephonique::where('traite_par_id', $utilisateurId)
            ->whereNotNull('traite_le')
            ->get(['id', 'appelant_nom', 'objet', 'traite_le'])
            ->map(fn ($a) => [
                'type' => 'appel_traite',
                'date' => $a->traite_le,
                'titre' => $a->objet ?: $a->appelant_nom,
                'meta' => $a->appelant_nom,
                'lien' => "/appels?appel={$a->id}",
            ]);

        return collect()
            ->concat($statuts)
            ->concat($consultations)
            ->concat($appelsSaisis)
            ->concat($appelsTraites)
            ->filter(fn ($e) => $e['date'] !== null)
            ->sortByDesc(fn ($e) => \Carbon\Carbon::parse($e['date'])->getTimestamp())
            ->values();
    }

    /**
     * Résout un document Qualité & Risque (compte rendu de visite, DUERP,
     * rapport d'audit...) OU un document du dossier RH "Temps d'échange"
     * (type_document.code = TempsEchange) : "Lu et approuvé" transitionne
     * vers Validé et traité, "Lu et rejeté" vers Incomplet/Rejeté — mêmes
     * transitions génériques que le reste de l'appli, seul le libellé
     * mémorisé (decision_qualite, nom conservé même pour Temps d'échange
     * pour ne pas ajouter une colonne pour un mécanisme identique) est
     * spécifique, pour un historique lisible.
     */
    public function resoudreQualite(Request $request, DocumentArchive $document, DocumentStatusService $service)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        // Qualité & Risque reste réservé aux administrateurs et au
        // Responsable Secteur Qualité (voir RoleSeeder — rôle RS_QUALITE).
        // "Temps d'échange" (RH) suit la même logique de décision mais sans
        // ce rôle spécialisé : le même droit que gérer n'importe quel autre
        // document suffit (peutGererDocument — déjà restreint par la
        // visibilité vérifiée ci-dessus).
        $document->loadMissing('typeDocument');
        $estTempsEchange = $document->typeDocument?->code === 'TempsEchange';
        $autorise = $utilisateur->estAdministrateur()
            || $utilisateur->hasPermission('traiter_qualite')
            || ($estTempsEchange && $this->peutGererDocument($document, $utilisateur));
        if (!$autorise) {
            return response()->json(['error' => "Vous n'avez pas le droit de traiter ce document."], 403);
        }

        $validated = $request->validate([
            'decision' => 'required|string|in:approuve,rejete',
        ]);

        $libelle = $validated['decision'] === 'approuve' ? 'Lu et approuvé' : 'Lu et rejeté';
        $nouveauStatut = $validated['decision'] === 'approuve' ? 'VALIDE_ET_TRAITE' : 'INCOMPLET_REJETE';

        try {
            $document->update(['decision_qualite' => $libelle]);
            $document = $service->transitionTo($document, $nouveauStatut);
            return response()->json($document, 200);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * Compteur agrégé pour la tuile du tableau de bord (Home.jsx) — courriers
     * entrants encore "En attente" de traitement, même public que ce droit
     * (voir resoudreCourrier() : Administrateurs + traiter_courrier).
     */
    public function courrierCompteurs()
    {
        $enAttente = DocumentArchive::where('sens_courrier', 'entrant')
            ->where('etat_courrier', 'En attente')
            ->count();

        return response()->json(['en_attente' => $enAttente], 200);
    }

    /**
     * Reprend la méthode de référencement utilisée par le pôle administratif
     * avant HIS Archives (demande explicite, 2026-10-07) : CRE-260405 = le
     * 5e courrier ENTRANT du mois d'avril 2026, CRS-260405 = le 5e SORTANT du
     * même mois (les deux compteurs sont indépendants : un même "260405" peut
     * exister une fois côté CRE et une fois côté CRS). Objectif explicite :
     * pouvoir écrire la référence à la main sur un document avant son
     * archivage, comme avant le logiciel — impossible avec l'ancien format
     * aléatoire (CRE-MTLLYGTI0). La date de référence est celle du courrier
     * lui-même (date_reception pour un entrant, date_envoi pour un sortant),
     * pas la date d'archivage dans le logiciel, pour rester fidèle au
     * registre papier (un courrier du 30 avril archivé le 2 mai reste un
     * courrier d'avril).
     *
     * Incrémente ATOMIQUEMENT le compteur dédié (voir CourrierCompteur et la
     * migration create_courrier_compteurs_table) — un simple count()+1 sur
     * document_archives pouvait donner la même référence à deux courriers
     * enregistrés presque en même temps (retour utilisateur : une recherche
     * faisait ressortir "un autre colis", deux colis avec la même référence).
     * lockForUpdate() seul ne suffit pas pour le tout premier courrier du
     * mois (aucune ligne à verrouiller) : la ligne est d'abord garantie
     * exister (create, avec repli sur une relecture verrouillée si une autre
     * requête l'a créée entre-temps — la contrainte unique sur `cle` fait
     * échouer la création en double plutôt que de laisser passer deux lignes).
     */
    private function genererReferenceCourrier(string $sensCourrier, ?string $date): string
    {
        // Logique déplacée dans le modèle (partagée avec update() et la
        // commande courriers:corriger-references).
        return CourrierCompteur::genererReference($sensCourrier, $date);
    }

    /**
     * Simple aperçu en lecture seule de la prochaine référence (voir
     * prochaineReferenceCourrier() ci-dessous) — ne touche JAMAIS au
     * compteur : l'ouverture répétée du formulaire "Nouveau courrier" (chaque
     * aperçu) ne doit pas consommer de numéros et créer des trous dans la
     * séquence pour des courriers jamais réellement enregistrés.
     */
    private function apercuProchaineReferenceCourrier(string $sensCourrier, ?string $date): string
    {
        $prefixe = $sensCourrier === 'entrant' ? 'CRE' : 'CRS';
        $dateReference = $date ? \Carbon\Carbon::parse($date) : now();
        $anneeMois = $dateReference->format('ym');
        $cle = "{$prefixe}-{$anneeMois}";

        $valeurActuelle = CourrierCompteur::where('cle', $cle)->value('valeur') ?? 0;
        $sequence = str_pad($valeurActuelle + 1, 2, '0', STR_PAD_LEFT);

        return "{$prefixe}-{$anneeMois}{$sequence}";
    }

    /**
     * Aperçu de la prochaine référence — appelé par CourrierForm.jsx AVANT
     * l'archivage, pour l'imprimer sur la fiche PDF générée côté sortant
     * (genererPdfCourrierSortant) avant même que le document existe en base.
     * Lecture seule (apercuProchaineReferenceCourrier(), pas
     * genererReferenceCourrier()) : ouvrir le formulaire sans jamais valider
     * ne doit pas consommer de numéro. store() recalcule la référence
     * définitive à l'enregistrement (source de vérité) ; un écart entre
     * l'aperçu et la référence finale reste possible si quelqu'un d'autre
     * enregistre un courrier entre-temps (quelqu'un a "pris le numéro"
     * avant), même logique qu'un registre papier.
     */
    public function prochaineReferenceCourrier(Request $request)
    {
        $validated = $request->validate([
            'sens_courrier' => 'required|string|in:entrant,sortant',
            'date' => 'nullable|date',
        ]);

        return response()->json([
            'reference' => $this->apercuProchaineReferenceCourrier($validated['sens_courrier'], $validated['date'] ?? null),
        ], 200);
    }

    /**
     * Analyse IA d'un fichier tout juste sélectionné, AVANT tout archivage —
     * appelé depuis ArchiverDocumentModal.jsx pour proposer titre/résumé/
     * référence/texte extrait, que l'utilisateur reste libre de modifier ou
     * ignorer avant de soumettre le vrai formulaire d'archivage (POST
     * /documents). Ne persiste rien : une simple suggestion, jamais un
     * document. Renvoie 200 avec des champs vides si l'IA n'est pas
     * configurée ou échoue — jamais une erreur qui bloquerait l'archivage
     * manuel classique.
     *
     * Comme AnalyserDocumentIA (job de rattrapage) : le PDF/image est lu
     * directement par Claude, le reste des formats bureautiques passe
     * d'abord par une conversion PDF via OnlyOfficeConversionService (voir
     * convertirFichierTemporaireEnPdf()).
     */
    public function analyserIa(Request $request, DocumentAnalysisIAService $service, GeminiFallbackService $gemini, OcrFallbackService $ocr, OnlyOfficeConversionService $conversion)
    {
        $extensionsBureautiques = implode(',', OnlyOfficeConversionService::EXTENSIONS_CONVERTIBLES);
        $request->validate([
            'file' => "required|file|extensions:pdf,jpg,jpeg,png,{$extensionsBureautiques}|max:32048",
        ]);

        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        $mimeType = \Symfony\Component\Mime\MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? $file->getMimeType();

        $reponseVide = [
            'titre_suggere' => null,
            'resume_suggere' => null,
            'objet_suggere' => null,
            'reference_suggeree' => null,
            'texte_extrait' => null,
        ];

        if ($mimeType === 'application/pdf' || str_starts_with($mimeType, 'image/')) {
            $contenuBase64 = base64_encode(file_get_contents($file->getRealPath()));
            $mimeAAnalyser = $mimeType;
        } elseif (OnlyOfficeConversionService::estConvertible($extension)) {
            $pdf = $this->convertirFichierTemporaireEnPdf($file, $extension, $conversion);
            if (!$pdf) {
                return response()->json($reponseVide, 200);
            }
            $contenuBase64 = base64_encode($pdf);
            $mimeAAnalyser = 'application/pdf';
        } else {
            return response()->json($reponseVide, 200);
        }

        $resultat = $service->analyserFichier($contenuBase64, $mimeAAnalyser);

        if (!$resultat || empty($resultat['texte_extrait'])) {
            // Claude indisponible : relais Gemini (gratuit), qui sait encore
            // proposer titre/résumé/référence, pas seulement le texte brut.
            $resultat = $gemini->analyserFichier($contenuBase64, $mimeAAnalyser) ?: $resultat;
        }

        if (!$resultat || empty($resultat['texte_extrait'])) {
            // Claude ET Gemini indisponibles : dernier recours OCR.space pour
            // au moins proposer le texte brut, sans titre/résumé/référence
            // suggérés (l'OCR seul ne sait pas en juger).
            $texteOcr = $ocr->extraireTexte(base64_decode($contenuBase64), $mimeAAnalyser);
            if ($texteOcr) {
                $resultat = array_merge($reponseVide, ['texte_extrait' => $texteOcr]);
            }
        }

        return response()->json($resultat ?? $reponseVide, 200);
    }

    /**
     * Stocke temporairement le fichier tout juste sélectionné (pas encore
     * archivé, donc pas de DocumentArchive/URL signée existante à réutiliser)
     * le temps qu'OnlyOffice aille le chercher pour la conversion, puis le
     * supprime immédiatement — la conversion est synchrone (voir
     * OnlyOfficeConversionService::convertirEnPdf()), le fichier n'a donc
     * besoin d'exister que le temps de cet appel.
     */
    private function convertirFichierTemporaireEnPdf(UploadedFile $file, string $extension, OnlyOfficeConversionService $conversion): ?string
    {
        $disk = Storage::disk(config('filesystems.document_disk'));
        $nomTemp = uniqid('analyse_', true) . '.' . $extension;
        $cheminTemp = 'temp_analyse/' . $nomTemp;
        $disk->makeDirectory('temp_analyse');
        $disk->put($cheminTemp, file_get_contents($file->getRealPath()));

        try {
            $urlSignee = URL::temporarySignedRoute('documents.fichier-temporaire', now()->addMinutes(10), ['nom' => $nomTemp]);
            return $conversion->convertirEnPdf($urlSignee, $extension, $nomTemp);
        } finally {
            $disk->delete($cheminTemp);
        }
    }

    /**
     * Sert le fichier temporaire déposé par convertirFichierTemporaireEnPdf()
     * — signature obligatoire (middleware 'signed'), jamais d'accès direct
     * sans le lien signé généré juste avant. basename() en filet de sécurité
     * supplémentaire contre toute tentative de remontée de chemin.
     */
    public function fichierTemporaireAnalyse(string $nom)
    {
        $disk = Storage::disk(config('filesystems.document_disk'));
        $chemin = 'temp_analyse/' . basename($nom);
        if (!$disk->exists($chemin)) {
            abort(404);
        }

        return response($disk->get($chemin), 200, [
            'Content-Type' => $disk->mimeType($chemin) ?? 'application/octet-stream',
        ]);
    }

    /**
     * Suggère à quel(s) service(s) transmettre un document déjà archivé, à
     * partir de son contenu déjà en base — pas de re-upload. Utilisé depuis
     * le panneau "Transmettre à un service" de DocView.jsx : ne fait que
     * pré-cocher des cases, la transmission elle-même reste un geste manuel
     * (voir DocumentAnalysisIAService::suggererTransmission()).
     */
    public function suggererTransmission(DocumentArchive $document, DocumentAnalysisIAService $service)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $resultat = $service->suggererTransmission($document);

        return response()->json($resultat ?? ['service_codes' => [], 'justification' => null], 200);
    }

    /**
     * Cas particulier d'une "Demande de congés" : au lieu d'une simple
     * transition de statut, le responsable secteur envoie directement le PDF
     * complété (section 3 "Décision de l'employeur" incrustée côté client,
     * voir congesPdf.js) — remplace le fichier, fait transitionner le statut,
     * puis envoie ce PDF final par e-mail au demandeur.
     */
    public function decisionConges(Request $request, DocumentArchive $document, DocumentStatusService $service)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }
        if (!$service->peutValider($document, $utilisateur)) {
            return response()->json(['error' => "Ce document n'appartient pas à votre service — vous pouvez le consulter, mais pas le traiter."], 403);
        }

        $validated = $request->validate([
            'file' => 'required|file|extensions:pdf|max:32048',
            'nouveau_statut' => 'required|string|in:VALIDE_ET_TRAITE,INCOMPLET_REJETE',
            'motif' => 'nullable|string',
            'nom_signataire' => 'required|string|max:255',
        ]);

        if ($erreur = $this->verifierVerrou($document, $utilisateur)) {
            return response()->json(['error' => $erreur], 409);
        }

        try {
            DB::beginTransaction();
            // Toujours majeure : c'est la version définitive du document (décision
            // de l'employeur incluse), pas un simple ajustement.
            $document = $this->remplacerFichier($document, $request->file('file'), $utilisateur->id, 'majeure');
            $document = $service->transitionTo($document, $validated['nouveau_statut'], $validated['motif'] ?? null);
            DB::commit();
        } catch (InvalidArgumentException $e) {
            DB::rollback();
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $th) {
            DB::rollback();
            report($th);
            return response()->json(['error' => "L'enregistrement de la décision a échoué. Réessayez dans quelques instants."], 500);
        }

        // Envoi au demandeur — best-effort : la décision est déjà enregistrée,
        // un souci d'e-mail (SMTP indisponible...) ne doit pas la faire échouer.
        try {
            $destinataire = $document->utilisateur;
            if ($destinataire?->mail) {
                Mail::to($destinataire->mail)->send(new CongeDecisionMail($document, $validated['nom_signataire'], $validated['motif'] ?? null));
            }
        } catch (\Throwable $th) {
            report($th);
        }

        return response()->json($document, 200);
    }

    /**
     * Cas particulier d'une "Demande de fiche de paie" (voir PaieForm.jsx) :
     * la Compta envoie le vrai bulletin en réponse — remplace le PDF
     * récapitulatif de la demande par ce fichier, range le document dans le
     * vrai dossier "Bulletin de paie" (sous-dossier au nom du salarié, créé
     * au besoin — même mécanisme que l'archivage automatique d'un dépôt
     * externe, voir store() ci-dessus), puis marque la demande traitée — le
     * salarié la retrouve alors avec le vrai fichier, sans étape de partage
     * supplémentaire, puisque `utilisateur_id` ne change jamais.
     */
    public function decisionPaie(Request $request, DocumentArchive $document, DocumentStatusService $service)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }
        if (!$service->peutValider($document, $utilisateur)) {
            return response()->json(['error' => "Ce document n'appartient pas à votre service — vous pouvez le consulter, mais pas le traiter."], 403);
        }

        $request->validate([
            'file' => 'required|file|extensions:pdf|max:32048',
        ]);

        if ($erreur = $this->verifierVerrou($document, $utilisateur)) {
            return response()->json(['error' => $erreur], 409);
        }

        $categorieBulletin = CategorieDocument::where('code', 'ComptpaieFinance')->first();
        $typeBulletin = $categorieBulletin
            ? TypeDocument::where('categorie_id', $categorieBulletin->id)->whereNull('parent_id')->where('libelle', 'Bulletin de paie')->first()
            : null;

        if ($typeBulletin?->categorieDocument?->estVerrouille()) {
            return response()->json(['error' => 'Le dossier "Bulletin de paie" est verrouillé — déverrouillez-le avant d\'envoyer cette fiche de paie.'], 423);
        }

        try {
            DB::beginTransaction();

            if ($typeBulletin) {
                $nomPersonne = trim((string) $document->nom_personne_concernee) ?: $document->utilisateur?->nom;
                if ($nomPersonne) {
                    $dossierPersonne = TypeDocument::firstOrCreate([
                        'categorie_id' => $typeBulletin->categorie_id,
                        'parent_id' => $typeBulletin->id,
                        'libelle' => $nomPersonne,
                    ]);
                    // Avant remplacerFichier() : le nouveau fichier doit être stocké
                    // sous le dossier final, pas sous celui de la demande d'origine.
                    $document->categorie_id = $typeBulletin->categorie_id;
                    $document->type_document_id = $dossierPersonne->id;
                    $document->save();
                }
            }

            // Toujours majeure : c'est le document final (le vrai bulletin),
            // pas un simple ajustement du PDF de demande.
            $document = $this->remplacerFichier($document, $request->file('file'), $utilisateur->id, 'majeure');
            $document = $service->transitionTo($document, 'VALIDE_ET_TRAITE');
            DB::commit();
        } catch (InvalidArgumentException $e) {
            DB::rollback();
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $th) {
            DB::rollback();
            report($th);
            return response()->json(['error' => "L'enregistrement a échoué. Réessayez dans quelques instants."], 500);
        }

        return response()->json($document, 200);
    }

    /**
     * Renomme un document depuis sa fiche (titre cliquable, voir DocView.jsx).
     *
     * Endpoint dédié plutôt que update() : celui-ci exige la catégorie, la
     * référence, l'auteur et le reste du formulaire d'archivage, qu'un simple
     * renommage n'a pas à renvoyer — et renvoyer ces champs depuis un champ de
     * titre serait le meilleur moyen d'en écraser un par inadvertance.
     *
     * Le renommage est journalisé dans l'historique du document : un titre qui
     * change sans trace rend un document introuvable pour qui le cherchait
     * sous son ancien nom.
     */
    public function renommer(Request $request, DocumentArchive $document)
    {
        $validated = $request->validate([
            'titre' => 'required|string|max:120',
        ]);

        $utilisateur = auth('api')->user();

        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }
        if (!$this->peutGererDocument($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas le droit de renommer ce document."], 403);
        }

        $ancien = $document->titre_document;
        $nouveau = trim($validated['titre']);
        if ($nouveau === '') {
            return response()->json(['error' => 'Le nom ne peut pas être vide.'], 422);
        }
        if ($nouveau === $ancien) {
            return response()->json($document->fresh(), 200);
        }

        $document->update(['titre_document' => $nouveau]);

        HistoriqueStatut::create([
            'document_archive_id' => $document->id,
            'utilisateur_id' => $utilisateur->id,
            'type_evenement' => 'renommage',
            // Le statut ne change pas : on répète le statut courant des deux
            // côtés pour que l'affichage de l'historique reste cohérent.
            'ancien_statut' => $document->status_doc,
            'nouveau_statut' => $document->status_doc,
            'date_changement' => now(),
            'motif_changement' => "Renommé de « {$ancien} » en « {$nouveau} »",
        ]);

        return response()->json($document->fresh(), 200);
    }

    /**
     * Date de fin de validité d'un document (titre de séjour, visite
     * médicale, formation...) — saisie par la RH au classement, demande
     * explicite 2026-11-22. Déclenche les rappels 60/30/7 jours avant (voir
     * documents:rappeler-validite) et l'alerte de « Mes papiers » côté
     * salarié. `null` retire la date.
     */
    public function definirValidite(Request $request, DocumentArchive $document)
    {
        $utilisateur = auth('api')->user();
        if (!$this->documentEstVisiblePar($document, $utilisateur)) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $autorise = !$utilisateur->estCompteDepot() && (
            $utilisateur->estAdministrateur()
            || $utilisateur->hasPermission('valider_documents')
            || $utilisateur->hasPermission('archiver_documents')
        );
        if (!$autorise) {
            return response()->json(['error' => "Seul le personnel qui valide ou archive les documents peut fixer une date de fin de validité."], 403);
        }

        $validated = $request->validate([
            'date_fin_validite' => 'nullable|date_format:Y-m-d|after:2000-01-01|before:2100-01-01',
        ]);

        $nouvelle = $validated['date_fin_validite'] ?? null;
        $ancienne = $document->date_fin_validite?->toDateString();

        if ($nouvelle !== $ancienne) {
            // Nouvelle date = nouveaux rappels, depuis le premier palier.
            $document->update([
                'date_fin_validite' => $nouvelle,
                'rappel_validite_palier' => null,
            ]);
        }

        return response()->json($document->fresh(), 200);
    }

    public function historique(DocumentArchive $document)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        return response()->json($document->historiqueStatuts, 200);
    }

    /**
     * Personnes ayant consulté le document (une entrée par utilisateur, voir la
     * contrainte unique sur consultations.utilisateur_id+document_id : ceci reflète
     * la première consultation de chacun, pas un journal de chaque ouverture).
     */
    public function consultations(DocumentArchive $document)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        $consultations = Consultation::with('user.personnels')
            ->where('document_id', $document->id)
            ->latest()
            ->get();

        return response()->json($consultations, 200);
    }

    /**
     * Vérifie l'intégrité du fichier archivé (checksum SHA-256).
     */
    public function verifierIntegrite(DocumentArchive $document)
    {
        if (!$this->documentEstVisiblePar($document, auth('api')->user())) {
            return response()->json(['error' => "Vous n'avez pas accès à ce document."], 403);
        }

        return response()->json(['integre' => $document->verifierIntegrite()], 200);
    }

    public function countDoc()
    {
        try {
            $documents = DocumentArchive::all();

            $counts = [
                'pdf' => 0,
                'doc' => 0,
                'docx' => 0,
                'xls' => 0,
                'xlsx' => 0,
                'csv' => 0,
                'ppt' => 0,
                'pptx' => 0,
                'others' => 0
            ];

            foreach ($documents as $document) {
                $extension = strtolower(pathinfo($document->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION));
                if (array_key_exists($extension, $counts)) {
                    $counts[$extension]++;
                } else {
                    $counts['others']++;
                }
            }

            return response()->json([
                'documents' => $documents,
                'counts' => $counts
            ], 200);
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => "La récupération des données a échoué. Réessayez dans quelques instants."], 500);
        }
    }
}
