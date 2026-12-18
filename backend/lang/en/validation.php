<?php

/*
| Les messages de validation sont en français, quelle que soit APP_LOCALE : tout le
| reste du serveur répond déjà en français (voir lang/fr/validation.php). Sans ce
| fichier, la langue « en » n'avait aucune traduction et l'écran affichait la clé
| brute (« validation.max.string »).
*/

return require __DIR__ . '/../fr/validation.php';
