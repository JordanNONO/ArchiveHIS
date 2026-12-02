<?php

/*
|--------------------------------------------------------------------------
| Accès par partie — le catalogue des parties de l'application
|--------------------------------------------------------------------------
|
| Un compte à « accès limité » (utilisateurs.acces_limite) n'ouvre que les
| parties qui lui sont accordées (table acces_modules). Un seul endroit pour
| ajouter une partie : ici. Le serveur refuse tout le reste (voir
| App\Http\Middleware\AccesParPartieMiddleware) — masquer le menu ne suffit pas.
|
| Chaque partie :
|  - `niveaux`    : ce qu'on peut accorder. 'consulter' = voir (GET), 'gerer' =
|                   voir ET modifier (POST/PUT/PATCH/DELETE).
|  - `prefixes`   : les premiers segments d'adresse de l'API qui lui appartiennent
|                   (sans « api/ »). Le plus long prefixe correspondant gagne.
|  - `permissions`: les permissions que chaque niveau donne — c'est ce qui évite
|                   de créer un rôle par cas : « Gérer les chèques » accorde
|                   gerer_cheques sans toucher aux rôles.
|  - `lectures_post` : adresses POST qui ne font que LIRE (un téléchargement, un
|                   suivi de consultation) : autorisées au niveau « consulter ».
|
| Par défaut un compte limité n'a accès à RIEN qui ne soit listé (messagerie,
| assistant, administration, bulletins de paie... fermés), sauf `toujours`.
|
*/

return [

    'modules' => [
        'cheques' => [
            'niveaux' => ['consulter', 'gerer'],
            'prefixes' => ['cheques'],
            'permissions' => ['gerer' => ['gerer_cheques']],
        ],
        // Aucune permission de simple consultation n'existe pour les appels
        // (la lecture exige gerer_appels) : un seul niveau.
        'appels' => [
            'niveaux' => ['gerer'],
            'prefixes' => ['appels'],
            'permissions' => ['gerer' => ['gerer_appels']],
        ],
        'telephonie' => [
            'niveaux' => ['consulter', 'gerer'],
            'prefixes' => ['telephonie'],
            'permissions' => ['consulter' => ['consulter_telephonie'], 'gerer' => ['gerer_telephonie']],
        ],
        'fluctuation' => [
            'niveaux' => ['consulter', 'gerer'],
            'prefixes' => ['fluctuations-rh', 'annonces-paie'],
            'permissions' => ['consulter' => ['consulter_fluctuation_rh'], 'gerer' => ['gerer_fluctuation_rh']],
        ],
        'pai' => [
            'niveaux' => ['consulter', 'gerer'],
            'prefixes' => ['pai', 'pai-objectifs'],
            'permissions' => ['gerer' => ['gerer_pai']],
        ],
        'personnel' => [
            'niveaux' => ['consulter'],
            'prefixes' => ['personnels', 'bureaux'],
            'permissions' => [],
        ],
        'activite' => [
            'niveaux' => ['consulter'],
            'prefixes' => ['activite'],
            'permissions' => ['consulter' => ['consulter_archives']],
        ],
        'stats' => [
            'niveaux' => ['consulter'],
            'prefixes' => ['statistiques'],
            'permissions' => [],
        ],
        // Les courriers SONT des documents (même circuit de statuts, même API) :
        // une seule partie « Documents et courriers » pour l'instant. Séparer
        // les courriers demanderait de filtrer chaque route de documents.
        'documents' => [
            'niveaux' => ['consulter', 'gerer'],
            'prefixes' => ['documents', 'categories', 'type-documents', 'consultations', 'recherche-globale', 'suivis-delais', 'telechargements', 'partages-externes'],
            'permissions' => [
                'consulter' => ['consulter_archives'],
                'gerer' => ['consulter_archives', 'creer_documents', 'valider_documents', 'archiver_documents', 'traiter_courrier', 'traiter_qualite', 'editer_documents_word'],
            ],
            'lectures_post' => ['consultations', 'categories/*/download', 'type-documents/*/download'],
        ],
    ],

    // Toujours ouvert à un compte limité, quel que soit son accès : l'identité,
    // les notifications, les préférences, l'aide. Jamais en écriture sur autre
    // chose que soi-même (voir les routes concernées).
    'toujours' => [
        'auth', 'notifications', 'push', 'parametres', 'formation',
        'personnels/profile', 'personnels/show',
    ],

    // La page « À traiter » rassemble documents, courriers, appels et chèques :
    // ouverte si au moins l'une de ces parties l'est ; chaque famille y est
    // ensuite filtrée selon les parties accordées (voir TraitementController).
    'traitement' => [
        'prefixes' => ['traitement'],
        'modules' => ['documents', 'appels', 'cheques'],
    ],
];
