<?php

namespace App\Services;

use App\Models\DocumentArchive;
use App\Models\Utilisateurs;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Assistant conversationnel (Claude, en boucle avec outil) qui aide le
 * personnel interne à retrouver/comprendre des documents archivés en langage
 * naturel — pas un simple "analyse ce fichier" comme DocumentAnalysisIAService,
 * mais un vrai échange à plusieurs tours qui peut chercher plusieurs fois
 * avant de répondre. Volontairement en LECTURE SEULE pour cette première
 * version (aucun outil de création/modification) : l'IA ne fait que
 * retrouver et résumer, jamais agir à la place de l'utilisateur.
 *
 * Ne renvoie JAMAIS un document que l'utilisateur ne devrait pas voir — la
 * recherche interne passe systématiquement par VisibiliteDocumentService,
 * exactement comme DocumentController::recherche().
 */
class AssistantIAService
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';
    private const API_VERSION = '2023-06-01';

    // Nombre max d'allers-retours "outil" avant de forcer une réponse texte —
    // évite qu'une question ambiguë ne fasse boucler l'IA indéfiniment (coût +
    // latence), un usage normal ne cherche qu'une ou deux fois.
    private const MAX_TOURS_OUTIL = 4;
    private const MAX_RESULTATS_RECHERCHE = 8;

    private array $documentsTrouves = [];

    /**
     * @param array $historique Liste ordonnée de ['role' => 'user'|'assistant', 'contenu' => string]
     *                          — les tours précédents de CETTE conversation, sans les détails d'outil
     *                          (reconstruits ici à chaque appel, plus simple que de sérialiser les blocs
     *                          tool_use/tool_result d'un tour à l'autre côté client).
     * @param bool $autoriseRedaction Réservé à l'encadrement (voir AssistantController::repondre() —
     *                          permission assistant_redaction) : sans ça, l'assistant reste volontairement
     *                          cantonné à la recherche, jamais à la rédaction (réponse à un courrier, email...).
     * @return array{reponse: string, documents: array}|null null si indisponible (clé absente, erreur API).
     */
    public function repondre(array $historique, string $message, Utilisateurs $utilisateur, bool $autoriseRedaction = false): ?array
    {
        $apiKey = config('services.anthropic.api_key');
        if (!$apiKey) {
            return null;
        }

        $this->documentsTrouves = [];

        $messages = [];
        foreach ($historique as $tour) {
            if (($tour['role'] ?? null) === 'user' || ($tour['role'] ?? null) === 'assistant') {
                $messages[] = ['role' => $tour['role'], 'content' => (string) ($tour['contenu'] ?? '')];
            }
        }
        $messages[] = ['role' => 'user', 'content' => $message];

        $outil = [
            'name' => 'rechercher_documents',
            'description' => "Recherche des documents déjà archivés par mots-clés (titre, résumé, objet, référence, contenu lu par OCR). Ne retourne que les documents visibles par l'utilisateur actuel, au plus " . self::MAX_RESULTATS_RECHERCHE . " résultats les plus pertinents.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'mots_cles' => ['type' => 'string', 'description' => 'Mots-clés de recherche, en français (ex: "fiche de paie Untel 2026").'],
                ],
                'required' => ['mots_cles'],
            ],
        ];

        // Second outil (voir fichesAide()) : contenu d'aide sur l'usage de
        // l'application elle-même — distinct de rechercher_documents, qui ne
        // porte que sur les documents archivés par le personnel. Sert le
        // centre d'aide conversationnel (page Formation/Aide) pour ne jamais
        // répondre "comment faire X" de mémoire.
        $outilAide = [
            'name' => 'rechercher_aide_appli',
            'description' => "Retourne les fiches d'aide officielles sur l'utilisation de l'application HIS Archivage elle-même (naviguer, archiver, créer un compte, rôles, courriers...). À utiliser dès qu'une question porte sur COMMENT UTILISER l'application, jamais pour retrouver un document précis.",
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [],
            ],
        ];

        $system = "Tu es l'assistant interne de Hetep Iaout Services (association d'aide à domicile). "
            . "Utilise l'outil rechercher_documents dès qu'une question porte sur un document précis, une personne, "
            . "une date, une référence ou un sujet à retrouver. Utilise l'outil rechercher_aide_appli dès qu'une "
            . "question porte sur COMMENT UTILISER l'application elle-même (naviguer, archiver, créer un compte, "
            . "comprendre les rôles...) plutôt que sur un document précis. Ne réponds jamais de mémoire dans les deux "
            . "cas : cherche toujours d'abord. Si la recherche ne renvoie rien d'utile, dis-le clairement plutôt que "
            . "d'inventer.\n\n";

        $system .= $autoriseRedaction
            ? "Tu as AUSSI un rôle de RÉDACTION : quand on te demande d'aider à écrire quelque chose (répondre à un "
                . "courrier, rédiger un email, reformuler un texte...), rédige directement une proposition claire et "
                . "professionnelle, adaptée à une association d'aide à domicile — inutile de chercher un document "
                . "pour ça. Si la demande fait référence à un document précis ('ce courrier', 'la lettre de "
                . "Untel'...) que tu n'as pas encore sous les yeux dans cette conversation, cherche-le d'abord avec "
                . "l'outil pour t'appuyer sur son contenu réel (résumé/objet) avant de rédiger — ne rédige jamais "
                . "une réponse à un document que tu n'as pas identifié.\n\n"
            // Sans la permission, on le dit explicitement plutôt que de laisser le modèle deviner —
            // sans cette phrase, Claude rédigeait parfois quand même sur simple demande polie.
            : "Tu n'as PAS de rôle de rédaction : si on te demande d'écrire un texte, un email ou une réponse à un "
                . "courrier, explique poliment que cette fonction est réservée à l'encadrement et propose plutôt de "
                . "rechercher le document concerné si c'est utile.\n\n";

        $system .= "Dans tous les cas : réponds en français, de façon concise et directe. Ne mentionne jamais les "
            . "identifiants techniques (ID, chemins de fichier) : le titre et la référence suffisent, l'interface "
            . "affiche déjà des liens cliquables vers les documents trouvés, inutile de les répéter sous forme d'URL.";

        try {
            for ($tour = 0; $tour < self::MAX_TOURS_OUTIL; $tour++) {
                $reponse = Http::withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => self::API_VERSION,
                ])->timeout(45)->post(self::API_URL, [
                    'model' => config('services.anthropic.model'),
                    'max_tokens' => 1024,
                    'system' => $system,
                    'messages' => $messages,
                    'tools' => [$outil, $outilAide],
                ]);

                if (!$reponse->successful()) {
                    Log::warning('AssistantIAService::repondre — appel API échoué', ['status' => $reponse->status()]);
                    return null;
                }

                $json = $reponse->json();
                $contenu = $json['content'] ?? [];
                $messages[] = ['role' => 'assistant', 'content' => $contenu];

                if (($json['stop_reason'] ?? null) !== 'tool_use') {
                    return [
                        'reponse' => $this->extraireTexte($contenu),
                        'documents' => array_values($this->documentsTrouves),
                    ];
                }

                $resultatsOutils = [];
                foreach ($contenu as $bloc) {
                    if (($bloc['type'] ?? null) !== 'tool_use') {
                        continue;
                    }
                    $resultats = $bloc['name'] === 'rechercher_aide_appli'
                        ? $this->fichesAide()
                        : $this->rechercherDocuments((string) ($bloc['input']['mots_cles'] ?? ''), $utilisateur);
                    $resultatsOutils[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $bloc['id'],
                        'content' => json_encode($resultats, JSON_UNESCAPED_UNICODE),
                    ];
                }
                $messages[] = ['role' => 'user', 'content' => $resultatsOutils];
            }

            // Limite de tours atteinte (cas rare) : ce qui a déjà été trouvé
            // reste utile à afficher même sans synthèse texte de l'IA.
            return [
                'reponse' => 'Voici ce que j\'ai trouvé.',
                'documents' => array_values($this->documentsTrouves),
            ];
        } catch (\Throwable $e) {
            Log::warning('AssistantIAService::repondre — exception', ['message' => $e->getMessage()]);
            return null;
        }
    }

    private function extraireTexte(array $contenu): string
    {
        $texte = '';
        foreach ($contenu as $bloc) {
            if (($bloc['type'] ?? null) === 'text') {
                $texte .= ($texte === '' ? '' : "\n") . ($bloc['text'] ?? '');
            }
        }
        return $texte;
    }

    /**
     * Même logique de recherche que DocumentController::recherche() (FULLTEXT
     * booléen + repli LIKE pour les requêtes courtes) — dupliquée volontairement
     * plutôt que dépendre du contrôleur HTTP depuis un service, voir aussi le
     * commentaire de recherche() sur pourquoi ce choix de mode.
     */
    private function rechercherDocuments(string $motsCles, Utilisateurs $utilisateur): array
    {
        $q = trim($motsCles);
        if ($q === '') {
            return [];
        }

        $query = DocumentArchive::with('categorieDocument', 'typeDocument');

        $mots = preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY);
        $motsIndexables = [];
        foreach ($mots as $mot) {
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

        (new VisibiliteDocumentService())->restreindre($query, $utilisateur);

        $documents = $query
            ->orderByRaw('MATCH(texte_recherche) AGAINST(?) DESC', [$q])
            ->limit(self::MAX_RESULTATS_RECHERCHE)
            ->get();

        $resultats = [];
        foreach ($documents as $document) {
            $resume = [
                'id' => $document->id,
                'titre' => $document->titre_document,
                'reference' => $document->code_reference,
                'extension' => strtolower(pathinfo((string) $document->chemin_stockage_serveur, PATHINFO_EXTENSION)) ?: 'pdf',
                'categorie' => $document->categorieDocument?->libelle_cat,
                'type' => $document->typeDocument?->libelle,
                'auteur' => $document->auteur,
                'date_archivage' => (string) ($document->date_archivage ?? $document->created_at?->toDateString()),
                'resume' => mb_substr((string) $document->resume, 0, 300),
            ];
            // Clé sur l'ID : dédoublonne naturellement si le même document
            // ressort de plusieurs recherches successives dans la même conversation.
            $this->documentsTrouves[$document->id] = $resume;
            $resultats[] = $resume;
        }

        return $resultats;
    }

    /**
     * Contenu d'aide sur l'usage de l'application elle-même — volontairement
     * en dur ici (pas de table dédiée) : ce n'est pas une donnée métier que
     * RH modifie au quotidien comme un document, mais un texte d'aide qui
     * évolue avec l'application, donc avec son code. Corpus volontairement
     * petit : toujours renvoyé en entier, à charge de l'IA d'y piocher ce qui
     * répond à la question (voir rechercher_aide_appli ci-dessus).
     */
    private function fichesAide(): array
    {
        return [
            [
                'theme' => 'Dossiers et documents',
                'contenu' => "Naviguer : cliquez une catégorie sur le tableau de bord pour ouvrir son contenu, comme un explorateur de fichiers. Créer un sous-dossier : dans un dossier ouvert, utilisez le bouton \"Nouveau sous-dossier\". Archiver un document : glissez-déposez un fichier ou utilisez le bouton \"Archiver\" — titre et référence sont générés automatiquement. Statuts : un document suit un circuit (soumis, en cours, validé, traité), visible dans sa fiche.",
            ],
            [
                'theme' => 'Rechercher un document',
                'contenu' => "La recherche globale (icône loupe en haut) cherche dans le titre, le résumé, l'objet, la référence et le contenu lu par OCR. Un clic droit sur un document propose \"Aperçu rapide\" sans l'ouvrir en entier.",
            ],
            [
                'theme' => 'Notifications',
                'contenu' => "La cloche en haut à droite regroupe les alertes (document à valider, courrier en attente...). Le badge rouge sur l'icône de l'onglet du navigateur indique des notifications non lues même depuis un autre onglet.",
            ],
            [
                'theme' => 'Personnel',
                'contenu' => "Depuis Personnel → \"Ajouter un personnel\", renseignez le nom et le rôle. Un compte est créé automatiquement si la personne doit se connecter à l'application.",
            ],
            [
                'theme' => 'Rôles et permissions',
                'contenu' => "Un rôle regroupe un ensemble de permissions (ex : \"archiver des documents\", \"gérer le personnel\"). Chaque personne a un rôle, qui détermine ce qu'elle peut voir et faire. Gérable depuis Administration → Rôles & permissions (réservé aux administrateurs).",
            ],
            [
                'theme' => 'Confidentialité des documents',
                'contenu' => "Chaque document a un niveau de confidentialité (Public, Interne, Confidentiel, Strictement confidentiel) choisi à l'archivage. La visibilité dépend aussi du service de la personne qui consulte. Un Administrateur voit toujours tout.",
            ],
            [
                'theme' => 'Courriers',
                'contenu' => "Depuis la page Courriers, \"Nouveau courrier\" permet d'enregistrer un courrier entrant (scan obligatoire) ou sortant (type : Courrier simple, Courrier recommandé, Main propre, Mail, Colis). Plusieurs fichiers peuvent être joints au même courrier.",
            ],
            [
                'theme' => 'Messagerie interne',
                'contenu' => "L'icône messagerie dans la barre du haut permet d'écrire à un collègue. \"Vider la discussion\" masque l'historique de son côté seulement, sans rien supprimer chez l'autre personne.",
            ],
        ];
    }
}
