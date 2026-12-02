<?php

/**
 * Portail : un Super Administrateur ouvre plusieurs installations de
 * l'application (HisDocs, Perstidoc, AG Doc…) avec une seule connexion.
 *
 * Chaque installation reste exactement la même application, avec ses propres
 * comptes et ses propres documents. Rien ne change pour ses utilisateurs : ces
 * réglages ne servent qu'à la connexion unique d'un Super Administrateur.
 *
 * À renseigner dans le .env de CHAQUE installation (voir .env.example) :
 *  - PORTAIL_ID : l'identifiant de CETTE installation (ex. his, perstidoc, agdoc)
 *  - PORTAIL_SECRET : le même secret long et aléatoire dans toutes les installations
 *  - PORTAIL_APPLICATIONS : la liste des installations, en JSON
 * Sans PORTAIL_SECRET, la fonction est désactivée.
 */
return [
    'id' => env('PORTAIL_ID', ''),
    'secret' => env('PORTAIL_SECRET', ''),
    'applications' => json_decode((string) env('PORTAIL_APPLICATIONS', '[]'), true) ?: [],
    // Durée de vie du jeton remis à l'installation choisie, en secondes.
    'validite' => 60,
];
