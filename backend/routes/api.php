<?php
use App\Http\Controllers\ActiviteController;
use App\Http\Controllers\AffectationController;
use App\Http\Controllers\AnnoncePaieController;
use App\Http\Controllers\AppelTelephoniqueController;
use App\Http\Controllers\BulletinPaieController;
use App\Http\Controllers\ParametreApplicationController;
use App\Http\Controllers\ChequeController;
use App\Http\Controllers\FluctuationRhController;
use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BureauController;
use App\Http\Controllers\CategorieController;
use App\Http\Controllers\ConsultationController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\FormationController;
use App\Http\Controllers\PaiController;
use App\Http\Controllers\HissapPaiController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\PersonnelController;
use App\Http\Controllers\RechercheController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\InscriptionController;
use App\Http\Controllers\MessagerieController;
use App\Http\Controllers\MotDePasseOublieController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PartageExterneController;
use App\Http\Controllers\MonEspaceController;
use App\Http\Controllers\TraitementController;
use App\Http\Controllers\ServiceMetierController;
use App\Http\Controllers\StatistiquesController;
use App\Http\Controllers\SuiviDelaiController;
use App\Http\Controllers\TelechargementController;
use App\Http\Controllers\TelephonieController;
use App\Http\Controllers\TypeDocumentController;
use App\Http\Middleware\AuthPersonnelMiddleware;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return "Api run sige";
});
//Authentification
/* Route::post('/auth', [AuthController::class, 'authenticate']);
Route::post('/login', [AuthController::class, 'login']); */

Route::group([
    "middleware"=>'api',
    "prefix"=>'auth'
], function($router){
    // throttle:5,1 = 5 tentatives par minute et par IP — sans ça, rien
    // n'empêchait un essai illimité de mots de passe en boucle (force brute).
    Route::post('/', [AuthController::class, 'authenticate'])->withoutMiddleware([AuthPersonnelMiddleware::class])->middleware('throttle:5,1');
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/espace', [AuthController::class, 'changerEspace']);
    Route::put('/update', [AuthController::class, 'update']);
    Route::post('/logout', [AuthController::class, 'logout']);
});

// Les espaces proposés à l'ouverture du site, avant la connexion.
Route::get('/espaces', [AuthController::class, 'espaces'])->withoutMiddleware([AuthPersonnelMiddleware::class]);

// Auto-inscription des comptes intervenant/bénéficiaire (pas de personnel interne),
// vérifiée par code à usage unique avant toute création de compte.
// Même logique de limitation qu'auth/ : un code à 6 chiffres n'a que 1 million
// de combinaisons, devinable par force brute sans throttle sur la vérification.
Route::post('/inscription/code', [InscriptionController::class, 'envoyerCode'])->withoutMiddleware([AuthPersonnelMiddleware::class])->middleware('throttle:3,1');
Route::post('/inscription/verifier', [InscriptionController::class, 'verifierEtCreer'])->withoutMiddleware([AuthPersonnelMiddleware::class])->middleware('throttle:5,1');

// Mot de passe oublié, par code à usage unique — universel à tout type de
// compte (personnel interne, intervenant, bénéficiaire).
Route::post('/mot-de-passe-oublie/code', [MotDePasseOublieController::class, 'envoyerCode'])->withoutMiddleware([AuthPersonnelMiddleware::class])->middleware('throttle:3,1');
Route::post('/mot-de-passe-oublie/reinitialiser', [MotDePasseOublieController::class, 'reinitialiser'])->withoutMiddleware([AuthPersonnelMiddleware::class])->middleware('throttle:5,1');

// Espace de consultation externe (avocats, experts-comptables...) : accès par
// token public + code à usage unique, jamais par le compte personnel.
Route::get('/partages-externes/{token}', [PartageExterneController::class, 'infos'])->withoutMiddleware([AuthPersonnelMiddleware::class]);
Route::post('/partages-externes/{token}/code', [PartageExterneController::class, 'envoyerCode'])->withoutMiddleware([AuthPersonnelMiddleware::class]);
Route::post('/partages-externes/{token}/verifier', [PartageExterneController::class, 'verifierCode'])->withoutMiddleware([AuthPersonnelMiddleware::class]);
Route::get('/partages-externes/{token}/document', [PartageExterneController::class, 'document'])->withoutMiddleware([AuthPersonnelMiddleware::class]);
Route::get('/partages-externes/{token}/telecharger', [PartageExterneController::class, 'telecharger'])->withoutMiddleware([AuthPersonnelMiddleware::class]);

//Bureau
Route::get('/bureaux', [BureauController::class, 'index']);
Route::post('/bureaux', [BureauController::class, 'store'])->middleware('permission:gerer_utilisateurs');
Route::get('/bureaux/{code_bureau}', [BureauController::class, 'show']);
Route::put('/bureaux/{code_bureau}', [BureauController::class, 'update'])->middleware('permission:gerer_utilisateurs');
Route::delete('/bureaux/{code_bureau}', [BureauController::class, 'destroy'])->middleware('permission:gerer_utilisateurs');

//Cathegorie
Route::get('/categories', [CategorieController::class, 'index']);
Route::post('/categories', [CategorieController::class, 'store'])->middleware('permission:gerer_categories');
Route::get('/categories/{id_cat}', [CategorieController::class, 'show']);
Route::put('/categories/{id_cat}', [CategorieController::class, 'update'])->middleware('permission:gerer_categories');
Route::delete('/categories/{id_cat}', [CategorieController::class, 'destroy'])->middleware('permission:gerer_categories');
Route::post('/categories/{id_cat}/download', [CategorieController::class, 'download'])->middleware('permission:consulter_archives');
Route::post('/categories/{folder}/favorite', [CategorieController::class, 'favorite']);
Route::post('/categories/{folder}/unfavorite', [CategorieController::class, 'unfavorite']);
Route::post('/categories/{folder}/share', [CategorieController::class, 'share']);
Route::post('/categories/{folder}/verrouiller', [CategorieController::class, 'verrouiller'])->middleware('permission:gerer_categories');
Route::post('/categories/{folder}/deverrouiller', [CategorieController::class, 'deverrouiller'])->middleware('permission:gerer_categories');

//Types de documents (sous-catégories)
Route::get('/type-documents', [TypeDocumentController::class, 'index']);
Route::post('/type-documents', [TypeDocumentController::class, 'store'])->middleware('permission:gerer_categories');
Route::put('/type-documents/{id}', [TypeDocumentController::class, 'update'])->middleware('permission:gerer_categories');
Route::put('/type-documents/{id}/move', [TypeDocumentController::class, 'move'])->middleware('permission:gerer_categories');
Route::delete('/type-documents/{id}', [TypeDocumentController::class, 'destroy'])->middleware('permission:gerer_categories');
Route::post('/type-documents/{id}/download', [TypeDocumentController::class, 'download'])->middleware('permission:consulter_archives');
//Consultation (seul le dépôt d'une nouvelle consultation reste ouvert à tout
// compte authentifié — la liste globale et le CRUD par ID n'étaient utilisés
// par aucune page du frontend et exposaient tout le journal de consultation)
Route::post('/consultations', [ConsultationController::class, 'store']);
//Documents
Route::get('/documents', [DocumentController::class, 'index']);
Route::get('/documents/count', [DocumentController::class, 'countDoc']);
Route::get('/documents/partages-recus', [DocumentController::class, 'partagesRecus']);
Route::post('/documents/partages-recus/marquer-tout-lu', [DocumentController::class, 'marquerTousPartagesLus']);
Route::post('/documents/partages-recus/{share}/marquer-lu', [DocumentController::class, 'marquerPartageLu']);
Route::get('/documents/trash', [DocumentController::class, 'trash']);
Route::get('/documents/a-traiter', [DocumentController::class, 'aTraiter']);
// La liste complète derrière « N à traiter » (le panneau de l'accueil n'en montre que 5 par catégorie).
Route::get('/documents/a-traiter/liste', [DocumentController::class, 'aTraiterListe']);
// Page « À traiter » : documents (ci-dessus), courriers, appels, chèques, et la relance de la bonne personne.
Route::get('/traitement/compteurs', [TraitementController::class, 'compteurs']);
Route::get('/traitement/courriers', [TraitementController::class, 'courriersListe']);
Route::get('/traitement/appels', [TraitementController::class, 'appelsListe'])->middleware('permission:gerer_appels');
Route::get('/traitement/cheques', [TraitementController::class, 'cheques']);
Route::get('/traitement/destinataires', [TraitementController::class, 'destinataires']);
Route::post('/traitement/relancer', [TraitementController::class, 'relancer']);
// Simple compteur (lecture) — ouvert à tout le personnel interne, comme le
// reste du registre des courriers ; seule l'action de traitement
// (resoudreCourrier ci-dessous) reste réservée à traiter_courrier.
Route::get('/documents/courrier/compteurs', [DocumentController::class, 'courrierCompteurs']);
Route::get('/documents/courrier/prochaine-reference', [DocumentController::class, 'prochaineReferenceCourrier']);
Route::get('/documents/recherche', [DocumentController::class, 'recherche']);

// Recherche globale (Ctrl/Cmd+K, voir RechercheGlobale.jsx) — personnel,
// documents, courriers, appels, chèques, PAI en une seule requête.
Route::get('/recherche-globale', [RechercheController::class, 'globale']);

// Assistant documentaire conversationnel (bulle de chat) — voir AssistantController.
// throttle:30,60 = 30 messages par heure et par compte (clé Anthropic payante,
// chaque message est un vrai appel API facturé — évite qu'un usage en boucle,
// volontaire ou accidentel, ne fasse grimper la facture sans contrôle).
Route::get('/assistant/historique', [AssistantController::class, 'historique']);
Route::delete('/assistant/historique', [AssistantController::class, 'effacerHistorique']);
Route::post('/assistant/message', [AssistantController::class, 'repondre'])->middleware('throttle:30,60');
// Auxiliaires affectés au bénéficiaire connecté — voir "Qualité de la prestation".
Route::get('/mes-auxiliaires', [AffectationController::class, 'mesAuxiliaires']);
Route::post('/documents', [DocumentController::class, 'store'])->middleware('permission:creer_documents');
Route::post('/documents/analyser-ia', [DocumentController::class, 'analyserIa'])->middleware('permission:creer_documents');
// show()/downloadVersion() servent le fichier brut en <img>/<iframe>/lien direct —
// aucun en-tête Authorization possible. Accès exclusivement via lien signé à durée
// limitée (voir lienFichier()/lienFichierVersion(), qui vérifient la visibilité
// avant de délivrer le lien) : la signature remplace l'authentification classique.
Route::get('/documents/{doc_id}', [DocumentController::class, 'show'])->name('documents.show')->middleware('signed')->withoutMiddleware([AuthPersonnelMiddleware::class]);
// Fichier pas encore archivé, le temps qu'OnlyOffice le convertisse en PDF
// pour l'analyse IA "à chaud" — voir DocumentController::analyserIa().
Route::get('/documents/temp-analyse/{nom}', [DocumentController::class, 'fichierTemporaireAnalyse'])->name('documents.fichier-temporaire')->middleware('signed')->withoutMiddleware([AuthPersonnelMiddleware::class]);
// Renommage depuis la fiche document (titre cliquable) — endpoint dédié,
// voir DocumentController::renommer(). Le droit est vérifié à l'intérieur
// (auteur du document ou rôle habilité), comme pour update().
// Habillage saisonnier du logo (voir ParametreApplicationController) :
// lecture ouverte à tout compte connecté — le logo est le même pour tous —
// et écriture réservée au Super Administrateur, vérifiée dans le contrôleur.
// Lecture SANS authentification : la page de connexion et les partages
// externes affichent eux aussi le logo, et doivent donc savoir s'ils
// l'habillent. N'expose qu'un booleen et un nom de fete, rien de sensible.
Route::get('/parametres/habillage-saisonnier', [ParametreApplicationController::class, 'habillageSaisonnier'])->withoutMiddleware([AuthPersonnelMiddleware::class]);
Route::put('/parametres/habillage-saisonnier', [ParametreApplicationController::class, 'majHabillageSaisonnier']);

Route::patch('/documents/{document}/titre', [DocumentController::class, 'renommer']);
Route::put('/documents/{doc_id}', [DocumentController::class, 'update']);
Route::delete('/documents/{doc_id}', [DocumentController::class, 'destroy']);
Route::post('/documents/{doc_id}/restore', [DocumentController::class, 'restore']);
Route::delete('/documents/{doc_id}/force', [DocumentController::class, 'forceDestroy']);
Route::get('/documents/{document}/meta', [DocumentController::class, 'meta']);
Route::get('/documents/{document}/lien-fichier', [DocumentController::class, 'lienFichier']);
Route::post('/documents/{document}/share', [DocumentController::class, 'share']);
Route::post('/documents/{document}/favorite', [DocumentController::class, 'favorite']);
Route::post('/documents/{document}/unfavorite', [DocumentController::class, 'unfavorite']);
Route::post('/documents/{document}/transition', [DocumentController::class, 'transition'])->middleware('permission:valider_documents');
Route::post('/documents/{document}/suggerer-transmission', [DocumentController::class, 'suggererTransmission'])->middleware('permission:valider_documents');
Route::post('/documents/{document}/courrier/resoudre', [DocumentController::class, 'resoudreCourrier'])->middleware('permission:valider_documents');
Route::post('/documents/{document}/courrier/relancer', [DocumentController::class, 'relancerCourrier'])->middleware('permission:valider_documents');
// Fiche de survol du registre (voir Courriers.jsx) : en LECTURE, donc ouverte
// à tout le personnel qui voit déjà la ligne, sans exiger valider_documents —
// elle ne montre rien de plus que ce que le détail du courrier affiche déjà.
Route::get('/documents/{document}/courrier/apercu', [DocumentController::class, 'apercuCourrier']);
Route::post('/documents/{document}/qualite/resoudre', [DocumentController::class, 'resoudreQualite'])->middleware('permission:valider_documents');
Route::post('/documents/{document}/decision-conges', [DocumentController::class, 'decisionConges'])->middleware('permission:valider_documents');
Route::post('/documents/{document}/decision-paie', [DocumentController::class, 'decisionPaie'])->middleware('permission:valider_documents');
Route::get('/documents/{document}/historique', [DocumentController::class, 'historique']);
// Droit vérifié dans la méthode (valider OU archiver), voir definirValidite().
Route::put('/documents/{document}/validite', [DocumentController::class, 'definirValidite']);
// « Mes papiers » de l'espace intervenant — chacun ne lit que ce qui le
// concerne, aucune permission particulière (voir MonEspaceController).
Route::get('/mon-espace/papiers', [MonEspaceController::class, 'papiers']);
Route::get('/mon-espace/bulletins/zip', [MonEspaceController::class, 'zipBulletins']);
Route::get('/documents/{document}/consultations', [DocumentController::class, 'consultations']);
Route::get('/documents/{document}/versions', [DocumentController::class, 'versions']);
Route::post('/documents/{document}/versions', [DocumentController::class, 'newVersion'])->middleware('permission:archiver_documents');
Route::post('/documents/{document}/verrouiller', [DocumentController::class, 'verrouiller'])->middleware('permission:archiver_documents');
Route::post('/documents/{document}/deverrouiller', [DocumentController::class, 'deverrouiller'])->middleware('permission:archiver_documents');
// Pas de permission ici volontairement : un déposant (intervenant/bénéficiaire)
// n'a ni archiver_documents ni valider_documents — corrigerEtRenvoyer() vérifie
// lui-même qu'il s'agit bien de son propre document, rejeté.
Route::post('/documents/{document}/corriger-et-renvoyer', [DocumentController::class, 'corrigerEtRenvoyer']);
Route::get('/documents/{document}/versions/{versionId}/download', [DocumentController::class, 'downloadVersion'])->name('documents.versions.download')->middleware('signed')->withoutMiddleware([AuthPersonnelMiddleware::class]);
Route::get('/documents/{document}/versions/{versionId}/lien-fichier', [DocumentController::class, 'lienFichierVersion']);
Route::delete('/documents/{document}/versions/{versionId}', [DocumentController::class, 'destroyVersion'])->middleware('permission:archiver_documents');
Route::get('/documents/{document}/versions/{versionId}/edition-word', [DocumentController::class, 'ouvrirEditionVersion'])->middleware('permission:editer_documents_word');
Route::post('/documents/{document}/versions/{versionId}/onlyoffice-callback', [DocumentController::class, 'callbackOnlyOfficeVersion'])->withoutMiddleware([AuthPersonnelMiddleware::class]);
Route::get('/documents/{document}/pieces-jointes', [DocumentController::class, 'piecesJointes']);
Route::get('/documents/{document}/pieces-jointes/{pieceId}/download', [DocumentController::class, 'downloadPieceJointe'])->name('documents.pieces-jointes.download')->middleware('signed')->withoutMiddleware([AuthPersonnelMiddleware::class]);
Route::get('/documents/{document}/pieces-jointes/{pieceId}/lien-fichier', [DocumentController::class, 'lienFichierPieceJointe']);
Route::delete('/documents/{document}/pieces-jointes/{pieceId}', [DocumentController::class, 'destroyPieceJointe'])->middleware('permission:archiver_documents');
Route::get('/documents/{document}/verifier-integrite', [DocumentController::class, 'verifierIntegrite']);
// Édition Word en ligne (OnlyOffice) — voir DocumentController::ouvrirEditionWord()/
// callbackOnlyOffice(). Le rappel est appelé par le SERVEUR OnlyOffice lui-même
// (jamais par un navigateur connecté à l'appli) : pas de permission:xxx, et
// hors du middleware d'authentification, exactement comme les routes "signed"
// ci-dessus — la signature JWT vérifiée dans la méthode fait office d'authentification.
// Aperçu bureautique en LECTURE (voir DocumentController::apercuOffice()) :
// pas de permission d'édition exigée et aucun verrou posé — consulter un
// document ne doit pas empêcher quelqu'un d'autre de l'ouvrir.
Route::get('/documents/{document}/apercu-office', [DocumentController::class, 'apercuOffice']);
Route::get('/documents/{document}/edition-word', [DocumentController::class, 'ouvrirEditionWord'])->middleware('permission:editer_documents_word');
Route::post('/documents/{document}/onlyoffice-callback', [DocumentController::class, 'callbackOnlyOffice'])->withoutMiddleware([AuthPersonnelMiddleware::class]);
Route::post('/documents/{document}/enregistrer-copie-word', [DocumentController::class, 'enregistrerCopieWord'])->middleware('permission:editer_documents_word');

// Suivi des délais (procédures à échéance légale/interne, alertes vert/orange/rouge)
Route::get('/categories/{categorie}/etapes-workflow', [SuiviDelaiController::class, 'etapesPourCategorie']);
Route::get('/suivis-delais', [SuiviDelaiController::class, 'index']);
Route::get('/suivis-delais/compteurs', [SuiviDelaiController::class, 'compteurs']);
Route::post('/documents/{document}/suivi-delai', [SuiviDelaiController::class, 'demarrer'])->middleware('permission:archiver_documents');
Route::post('/suivis-delais/{suivi}/avancer', [SuiviDelaiController::class, 'avancer'])->middleware('permission:valider_documents');
Route::post('/suivis-delais/{suivi}/cloturer', [SuiviDelaiController::class, 'cloturer'])->middleware('permission:valider_documents');

// Registre des appels téléphoniques — table dédiée, indépendante des
// documents/courriers (voir AppelTelephonique). Accès réservé (lecture
// comprise) au personnel du service Administratif + Administrateur.
Route::get('/appels', [AppelTelephoniqueController::class, 'index'])->middleware('permission:gerer_appels');
Route::get('/appels/compteurs', [AppelTelephoniqueController::class, 'compteurs'])->middleware('permission:gerer_appels');
Route::post('/appels', [AppelTelephoniqueController::class, 'store'])->middleware('permission:gerer_appels');
Route::put('/appels/{appel}', [AppelTelephoniqueController::class, 'update'])->middleware('permission:gerer_appels');
Route::delete('/appels/{appel}', [AppelTelephoniqueController::class, 'destroy'])->middleware('permission:gerer_appels');
Route::post('/appels/{appel}/marquer-traite', [AppelTelephoniqueController::class, 'marquerTraite'])->middleware('permission:gerer_appels');
Route::post('/appels/{appel}/relancer', [AppelTelephoniqueController::class, 'relancer'])->middleware('permission:gerer_appels');

// Registre des chèques reçus — voir ChequeController. Lecture ouverte à tout
// le personnel interne (juste authentifié via AuthPersonnelMiddleware,
// appliqué globalement à ce fichier) — seules les actions qui modifient
// quelque chose restent réservées à gerer_cheques (Comptabilité/Administratif).
Route::get('/cheques', [ChequeController::class, 'index']);
Route::get('/cheques/compteurs', [ChequeController::class, 'compteurs']);
Route::post('/cheques', [ChequeController::class, 'store'])->middleware('permission:gerer_cheques');
// Avant /cheques/{cheque} : sinon Laravel essaie de lier "bordereau" comme un
// id de chèque (liaison de modèle implicite) et échoue en 404 avant d'arriver ici.
Route::put('/cheques/bordereau', [ChequeController::class, 'updateBordereau'])->middleware('permission:gerer_cheques');
Route::put('/cheques/{cheque}', [ChequeController::class, 'update'])->middleware('permission:gerer_cheques');
Route::delete('/cheques/{cheque}', [ChequeController::class, 'destroy'])->middleware('permission:gerer_cheques');
Route::post('/cheques/{cheque}/marquer-traite', [ChequeController::class, 'marquerTraite'])->middleware('permission:gerer_cheques');
Route::post('/cheques/{cheque}/attacher-document', [ChequeController::class, 'attacherDocument'])->middleware('permission:gerer_cheques');
Route::get('/cheques/{cheque}/scan', [ChequeController::class, 'scan']);

// Messagerie interne (conversations à deux, façon LinkedIn) — voir
// MessagerieController. Juste authentifié suffit (AuthPersonnelMiddleware,
// global à ce fichier) : chacun ne voit que ses propres conversations
// (filtrage par participant dans le contrôleur), pas besoin d'une
// permission dédiée.
Route::get('/messagerie/conversations', [MessagerieController::class, 'conversations']);
Route::get('/messagerie/personnes', [MessagerieController::class, 'personnes']);
Route::post('/messagerie/conversations/demarrer', [MessagerieController::class, 'demarrer']);
Route::get('/messagerie/conversations/{conversation}/messages', [MessagerieController::class, 'messages']);
Route::post('/messagerie/conversations/{conversation}/messages', [MessagerieController::class, 'envoyer']);
Route::post('/messagerie/conversations/{conversation}/lu', [MessagerieController::class, 'marquerLu']);
Route::post('/messagerie/conversations/{conversation}/vider', [MessagerieController::class, 'viderConversation']);
Route::post('/messagerie/conversations/{conversation}/saisie', [MessagerieController::class, 'signalerSaisie']);
Route::put('/messagerie/messages/{message}', [MessagerieController::class, 'modifierMessage']);
Route::delete('/messagerie/messages/{message}', [MessagerieController::class, 'supprimerMessage']);

// Fluctuation RH (éléments variables de paie du mois) — voir
// FluctuationRhController. Pas ouverte à tout le personnel (données de santé
// et de rémunération) : la lecture demande au minimum
// consulter_fluctuation_rh, toute écriture demande gerer_fluctuation_rh.
Route::middleware('permission:gerer_fluctuation_rh,consulter_fluctuation_rh')->group(function () {
    Route::get('/fluctuations-rh', [FluctuationRhController::class, 'index']);
    Route::get('/fluctuations-rh/mois', [FluctuationRhController::class, 'mois']);
    Route::get('/fluctuations-rh/compteurs', [FluctuationRhController::class, 'compteurs']);
    Route::get('/fluctuations-rh/salaries', [FluctuationRhController::class, 'salaries']);
    // Annonces à la paie du mois (voir AnnoncePaieController) : affichées
    // dans la même page, donc visibles dès la consultation.
    Route::get('/annonces-paie', [AnnoncePaieController::class, 'index']);
    Route::get('/annonces-paie/{annonce}/piece', [AnnoncePaieController::class, 'piece']);
});

Route::middleware('permission:gerer_fluctuation_rh')->group(function () {
    Route::post('/annonces-paie', [AnnoncePaieController::class, 'store']);
    // POST et non PUT : le formulaire envoie un fichier, donc du multipart,
    // que PHP ne sait pas lire sur une requête PUT.
    Route::post('/annonces-paie/{annonce}', [AnnoncePaieController::class, 'update']);
    Route::post('/annonces-paie/{annonce}/statut', [AnnoncePaieController::class, 'changerStatut']);
    Route::delete('/annonces-paie/{annonce}', [AnnoncePaieController::class, 'destroy']);

    Route::post('/fluctuations-rh', [FluctuationRhController::class, 'store']);
    Route::post('/fluctuations-rh/importer', [FluctuationRhController::class, 'importer']);
    Route::post('/fluctuations-rh/mois/{mois}/statut', [FluctuationRhController::class, 'changerStatut']);
    Route::put('/fluctuations-rh/{fluctuation}', [FluctuationRhController::class, 'update']);
    Route::delete('/fluctuations-rh/{fluctuation}', [FluctuationRhController::class, 'destroy']);
});


//PAI (Projets d'Accompagnement Individualisé) — même principe que les
// chèques ci-dessus : lecture ouverte à tout le personnel interne, seules
// les actions qui modifient un dossier/objectif restent réservées à gerer_pai.
Route::get('/pai', [PaiController::class, 'index']);
Route::post('/pai', [PaiController::class, 'store'])->middleware('permission:gerer_pai');
Route::post('/pai/protocole', [PaiController::class, 'storeAvecProtocole'])->middleware('permission:gerer_pai');
Route::get('/pai/compteurs', [PaiController::class, 'compteurs']);
// Import depuis HisSAP — déclaré avant /pai/{id} pour ne pas être capturé par lui.
Route::get('/pai/hissap', [HissapPaiController::class, 'index'])->middleware('permission:gerer_pai');
Route::post('/pai/hissap/importer', [HissapPaiController::class, 'importer'])->middleware('permission:gerer_pai');
Route::post('/pai/{id}/resynchroniser', [HissapPaiController::class, 'resynchroniser'])->middleware('permission:gerer_pai');
Route::get('/pai/{id}', [PaiController::class, 'show']);
Route::put('/pai/{id}', [PaiController::class, 'updateDossier'])->middleware('permission:gerer_pai');
Route::put('/pai/{id}/protocole', [PaiController::class, 'updateProtocole'])->middleware('permission:gerer_pai');
// Documents joints (PAI d'origine) : lecture ouverte à qui a accès au dossier
// (vérifié dans le contrôleur), ajout/suppression réservés à gerer_pai.
Route::get('/pai/{id}/documents/{documentId}', [PaiController::class, 'document']);
Route::post('/pai/{id}/documents', [PaiController::class, 'storeDocument'])->middleware('permission:gerer_pai');
Route::delete('/pai/{id}/documents/{documentId}', [PaiController::class, 'destroyDocument'])->middleware('permission:gerer_pai');
Route::post('/pai/{id}/cloturer', [PaiController::class, 'cloturer'])->middleware('permission:gerer_pai');
Route::post('/pai/{id}/reouvrir', [PaiController::class, 'reouvrir'])->middleware('permission:gerer_pai');
Route::post('/pai/{id}/objectifs', [PaiController::class, 'storeObjectif'])->middleware('permission:gerer_pai');
Route::put('/pai-objectifs/{id}', [PaiController::class, 'updateObjectif'])->middleware('permission:gerer_pai');
Route::post('/pai-objectifs/{id}/toggle', [PaiController::class, 'toggleObjectif'])->middleware('permission:gerer_pai');
Route::delete('/pai-objectifs/{id}', [PaiController::class, 'destroyObjectif'])->middleware('permission:gerer_pai');

// Jetons d'API (agent externe) — voir ApiTokenController, réservé aux administrateurs.
Route::get('/api-tokens', [ApiTokenController::class, 'index']);
Route::post('/api-tokens', [ApiTokenController::class, 'store']);
Route::delete('/api-tokens/{id}', [ApiTokenController::class, 'destroy']);

//Personnels
Route::get('/personnels', [PersonnelController::class, 'index']);
Route::get('/personnels/{personnel}/dossier', [DocumentController::class, 'dossierPersonne']);
Route::get('/personnels/connectes', [PersonnelController::class, 'connectes'])->middleware('permission:gerer_utilisateurs');
Route::post('/personnels', [PersonnelController::class, 'store'])->middleware('permission:gerer_utilisateurs');
Route::get('/personnels/show', [PersonnelController::class, 'show']);
Route::put('/personnels', [PersonnelController::class, 'update']);
Route::post('/personnels/profile', [PersonnelController::class, 'updateProfile']);
Route::delete('/personnels', [PersonnelController::class, 'destroy']);
Route::put('/personnels/{id}', [PersonnelController::class, 'updateById'])->middleware('permission:gerer_utilisateurs');
Route::post('/personnels/{id}/regenerer-mot-de-passe', [PersonnelController::class, 'regenererMotDePasse'])->middleware('permission:gerer_utilisateurs');
Route::delete('/personnels/{id}', [PersonnelController::class, 'destroyById'])->middleware('permission:gerer_utilisateurs');

//Roles
Route::get('/roles', [RoleController::class, 'index']);
Route::post('/roles', [RoleController::class, 'store'])->middleware('permission:gerer_roles');
Route::get('/roles/{code_role}', [RoleController::class, 'show']);
Route::put('/roles/{code_role}', [RoleController::class, 'update'])->middleware('permission:gerer_roles');
Route::delete('/roles/{code_role}', [RoleController::class, 'destroy'])->middleware('permission:gerer_roles');
Route::post('/roles/{role}/permissions', [RoleController::class, 'attachPermissions'])->middleware('permission:gerer_roles');
Route::delete('/roles/{role}/permissions/{permission}', [RoleController::class, 'detachPermission'])->middleware('permission:gerer_roles');

// Notifications système du navigateur (Web Push)
Route::get('/push/vapid-public-key', [PushSubscriptionController::class, 'vapidPublicKey']);
Route::post('/push/subscriptions', [PushSubscriptionController::class, 'store']);
Route::delete('/push/subscriptions', [PushSubscriptionController::class, 'destroy']);
// Bouton « Rappeler dans 1 h » cliqué dans la notification système : appelé
// par sw.js, qui n'a pas de jeton — la signature fait office d'authentification.
Route::get('/push/reporter/{cle}', [PushSubscriptionController::class, 'reporter'])->name('push.reporter')->middleware('signed')->withoutMiddleware([AuthPersonnelMiddleware::class]);

//Notifications
Route::get('/notifications', [NotificationController::class, 'index']);
Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);

//Permissions
Route::get('/permissions', [PermissionController::class, 'index']);
Route::post('/permissions', [PermissionController::class, 'store'])->middleware('permission:gerer_permissions');
Route::get('/permissions/{permission}', [PermissionController::class, 'show']);
Route::put('/permissions/{permission}', [PermissionController::class, 'update'])->middleware('permission:gerer_permissions');
Route::delete('/permissions/{permission}', [PermissionController::class, 'destroy'])->middleware('permission:gerer_permissions');

//Services métier
Route::get('/services-metier', [ServiceMetierController::class, 'index']);
Route::post('/services-metier', [ServiceMetierController::class, 'store'])->middleware('permission:gerer_services_metier');
Route::get('/services-metier/{service}', [ServiceMetierController::class, 'show']);
Route::put('/services-metier/{service}', [ServiceMetierController::class, 'update'])->middleware('permission:gerer_services_metier');
Route::delete('/services-metier/{service}', [ServiceMetierController::class, 'destroy'])->middleware('permission:gerer_services_metier');
Route::get('/services-metier/{service}/archives', [ServiceMetierController::class, 'archives'])->middleware('permission:consulter_archives');

//Activité (fil global, tous documents)
Route::get('/activite', [ActiviteController::class, 'index'])->middleware('permission:consulter_archives');

// Statistiques : vue globale (Administrator/Viewer) ou personnelle (reste du
// personnel interne) — pas de middleware permission ici, StatistiquesController
// tranche lui-même selon le rôle (un Éditeur {service} n'a pas consulter_archives
// mais doit quand même accéder à ses propres statistiques).
Route::get('/statistiques', [StatistiquesController::class, 'index']);

// Formation du personnel interne (support unique : vidéo + PDF) — même
// principe de lien signé que documents.show() : un <video>/lien direct ne
// peut pas porter d'en-tête Authorization.
Route::get('/formation', [FormationController::class, 'show']);
Route::post('/formation', [FormationController::class, 'update']);
Route::get('/formation/video', [FormationController::class, 'video'])->name('formation.video')->middleware('signed')->withoutMiddleware([AuthPersonnelMiddleware::class]);
Route::get('/formation/pdf', [FormationController::class, 'pdf'])->name('formation.pdf')->middleware('signed')->withoutMiddleware([AuthPersonnelMiddleware::class]);

//Téléchargements groupés (ZIP de dossier, générés en tâche de fond)
Route::get('/telechargements', [TelechargementController::class, 'index']);
Route::get('/telechargements/{id}/fichier', [TelechargementController::class, 'fichier'])
    ->name('telechargements.fichier')
    ->middleware('signed')
    ->withoutMiddleware([AuthPersonnelMiddleware::class]);

// Téléphonie : parc des téléphones et des lignes SIM confiés aux salariés
// (voir TelephonieController). Même découpage que la Fluctuation RH — la
// lecture demande au minimum consulter_telephonie, toute écriture demande
// gerer_telephonie. Réservé, parce qu'une ligne est rattachée nominativement
// à quelqu'un et que la table porte des codes PIN/PUK.
Route::middleware('permission:gerer_telephonie,consulter_telephonie')->group(function () {
    Route::get('/telephonie', [TelephonieController::class, 'index']);
    Route::get('/telephonie/salaries-sans-telephone', [TelephonieController::class, 'salariesSansTelephone']);
    // Univers combiné personnels + noms de la Fluctuation RH, pour les
    // sélecteurs de salarié des formulaires (remise, transfert, incident) —
    // voir TelephonieController::universSalaries().
    Route::get('/telephonie/salaries', [TelephonieController::class, 'salaries']);
});

Route::middleware('permission:gerer_telephonie')->group(function () {
    Route::post('/telephonie/appareils', [TelephonieController::class, 'storeAppareil']);
    Route::put('/telephonie/appareils/{appareil}', [TelephonieController::class, 'updateAppareil']);
    Route::delete('/telephonie/appareils/{appareil}', [TelephonieController::class, 'destroyAppareil']);

    Route::post('/telephonie/lignes', [TelephonieController::class, 'storeLigne']);
    Route::put('/telephonie/lignes/{ligne}', [TelephonieController::class, 'updateLigne']);
    Route::delete('/telephonie/lignes/{ligne}', [TelephonieController::class, 'destroyLigne']);
    // Lecture des codes SIM : jamais dans la liste, et chaque accès journalisé.
    Route::get('/telephonie/lignes/{ligne}/codes', [TelephonieController::class, 'codesLigne']);

    Route::post('/telephonie/remises', [TelephonieController::class, 'storeRemise']);
    Route::post('/telephonie/detentions/{detention}/cloturer', [TelephonieController::class, 'cloturerDetention']);
    Route::post('/telephonie/detentions/{detention}/ignorer-alerte', [TelephonieController::class, 'ignorerAlerte']);
    Route::delete('/telephonie/detentions/{detention}/ignorer-alerte', [TelephonieController::class, 'retablirAlerte']);
    Route::post('/telephonie/reprise', [TelephonieController::class, 'storeReprise']);

    Route::post('/telephonie/incidents', [TelephonieController::class, 'storeIncident']);
    Route::put('/telephonie/incidents/{incident}', [TelephonieController::class, 'updateIncident']);
    Route::delete('/telephonie/incidents/{incident}', [TelephonieController::class, 'destroyIncident']);
});

// Depot groupe et envoi par mail des bulletins de paie (voir
// BulletinPaieController) - reserve aux administrateurs et super
// administrateurs, demande explicite 2026-11-18. Aucune permission
// accordable ici : estAdministrateur() uniquement (AdminSeulementMiddleware),
// distinct du systeme de permissions par role utilise ailleurs.
Route::middleware('admin')->group(function () {
    Route::post('/bulletins-paie', [BulletinPaieController::class, 'store']);
    Route::get('/bulletins-paie/envoi', [BulletinPaieController::class, 'apercuEnvoi']);
    Route::post('/bulletins-paie/envoi', [BulletinPaieController::class, 'envoyer']);
    Route::get('/bulletins-paie/envois', [BulletinPaieController::class, 'envois']);
    Route::get('/bulletins-paie/suivi', [BulletinPaieController::class, 'suivi']);
    Route::get('/bulletins-paie/salaries', [BulletinPaieController::class, 'salaries']);
    Route::put('/bulletins-paie/contacts', [BulletinPaieController::class, 'enregistrerContact']);
});
