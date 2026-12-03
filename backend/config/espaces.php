<?php

/**
 * Les espaces : HisDocs, Perstidoc et AG Doc sont trois applications complètes
 * (mêmes pages, mêmes droits) sur le même site, chacune avec SA PROPRE base de
 * données — aucune donnée n'est partagée, aucune fuite n'est possible par un
 * oubli de filtre.
 *
 * HisDocs est toujours la base actuelle (DB_DATABASE). Perstidoc et AG Doc
 * n'apparaissent qu'une fois leur base renseignée dans le .env :
 *
 *   ESPACE_PERSTIDOC_DB=perstidoc_archives
 *   ESPACE_AGDOC_DB=agdoc_archives
 *
 * Elles utilisent le même serveur et les mêmes identifiants que DB_* : l'utilisateur
 * de la base doit avoir les droits sur ces bases (voir le guide de création).
 * Sans ces lignes, rien ne change : l'application reste HisDocs seule.
 */
return [
    'liste' => [
        'his' => [
            'id' => 1, 'nom' => 'HisDocs', 'sous_titre' => 'Hetep Iaout Services', 'sigle' => 'HIS', 'couleur' => '#2B7BC4',
            // HisDocs : la base de départ, quelle qu'elle soit (voir App\Support\Espaces).
            'database' => null,
        ],
        'perstidoc' => [
            'id' => 2, 'nom' => 'Prestidocs', 'sous_titre' => null, 'sigle' => 'PER', 'couleur' => '#1F8A77',
            'database' => env('ESPACE_PERSTIDOC_DB'),
        ],
        'agdoc' => [
            'id' => 3, 'nom' => 'AGDocs', 'sous_titre' => null, 'sigle' => 'AG', 'couleur' => '#C47F1E',
            'database' => env('ESPACE_AGDOC_DB'),
        ],
    ],
];
