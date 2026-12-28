<?php

namespace App\Console\Commands;

use App\Http\Controllers\PaiController;
use App\Models\CategorieDocument;
use App\Models\PaiDossier;
use App\Models\Utilisateurs;
use App\Services\PaiDocumentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * Reprend les PAI existants des clients (classeur « PAI clients » : un dossier
 * par client, nommé « NOM Prénom - CLIxxxx », contenant le PAI scanné ou Word)
 * dans le module PAI : un dossier PAI par client, le document d'origine joint,
 * et le responsable de secteur lu sur la page de garde du PAI.
 *
 * Rejouable : le code client identifie le dossier, l'empreinte du fichier
 * identifie le document — relancer ne crée ni doublon ni modification de ce
 * qui a été réaffecté ou complété depuis.
 */
class ImporterPaiClients extends Command
{
    protected $signature = 'pai:importer-clients
        {source : Dossier « PAI clients » extrait, ou son fichier .zip}
        {--responsables= : CSV « Code;Responsable » (défaut : database/data/pai_responsables_clients.csv)}
        {--defaut= : Id du compte qui reçoit les dossiers sans responsable identifié (défaut : premier administrateur)}
        {--a-blanc : Affiche ce qui serait fait, sans rien écrire}';

    protected $description = "Crée un dossier PAI par client à partir du classeur « PAI clients » et y joint le document d'origine";

    /** @var string[] dossiers temporaires créés pour un zip, nettoyés en fin de commande */
    private array $temporaires = [];

    public function handle(PaiDocumentService $documents): int
    {
        $aBlanc = (bool) $this->option('a-blanc');

        $categorieId = CategorieDocument::where('libelle_cat', PaiController::LIBELLE_CATEGORIE_DEFAUT)->value('id');
        if (!$categorieId) {
            $this->error('Catégorie "' . PaiController::LIBELLE_CATEGORIE_DEFAUT . '" introuvable — lancez les seeders de catégories.');
            return self::FAILURE;
        }

        $defaut = $this->compteParDefaut();
        if (!$defaut) {
            $this->error("Aucun compte pour recevoir les dossiers sans responsable : indiquez --defaut=<id>.");
            return self::FAILURE;
        }

        $fichierResponsables = $this->option('responsables') ?: database_path('data/pai_responsables_clients.csv');
        if (!is_file($fichierResponsables)) {
            $this->error("Fichier des responsables introuvable : {$fichierResponsables}");
            return self::FAILURE;
        }
        $responsablesParCode = $this->lireResponsables($fichierResponsables);
        $comptes = $this->indexerComptes();

        try {
            $clients = $this->lireSource((string) $this->argument('source'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            $this->nettoyer();
            return self::FAILURE;
        }
        if (!$clients) {
            $this->error('Aucun dossier client (« NOM Prénom - CLIxxxx ») trouvé dans cette source.');
            $this->nettoyer();
            return self::FAILURE;
        }

        $this->info(($aBlanc ? '[À BLANC] ' : '') . count($clients) . ' client(s), dossiers affectés par défaut à : ' . $defaut->nom);

        $lignes = [];
        $erreurs = 0;
        $surDefaut = [];

        foreach ($clients as $code => $client) {
            $nomResponsable = $responsablesParCode[$code] ?? null;
            $responsable = $nomResponsable ? $this->trouverCompte($nomResponsable, $comptes) : null;
            $origine = $responsable ? 'lu sur le PAI' : 'défaut';
            if (!$responsable) {
                $responsable = $defaut;
                $surDefaut[] = $client['beneficiaire'] . " ({$code})" . ($nomResponsable ? " — « {$nomResponsable} » sans compte" : '');
            }

            try {
                [$action, $nbDocs] = $aBlanc
                    ? $this->simuler($code, $client)
                    : $this->importerClient($code, $client, $responsable, $categorieId, $defaut, $documents);
            } catch (Throwable $e) {
                $erreurs++;
                $lignes[] = [$code, $client['beneficiaire'], $responsable->nom . " ({$origine})", count($client['fichiers']), 'ERREUR : ' . $e->getMessage()];
                continue;
            }

            $lignes[] = [$code, $client['beneficiaire'], $responsable->nom . " ({$origine})", $nbDocs, $action];
        }

        $this->table(['Code', 'Bénéficiaire', 'Responsable', 'Docs joints', 'Résultat'], $lignes);

        if ($surDefaut) {
            $this->warn(count($surDefaut) . " dossier(s) affecté(s) à {$defaut->nom} faute de responsable identifié — à réaffecter dans la fiche PAI :");
            foreach ($surDefaut as $ligne) {
                $this->line("  - {$ligne}");
            }
        }
        if ($erreurs) {
            $this->error("{$erreurs} client(s) en erreur — corrigez puis relancez (la commande est rejouable).");
        }

        $this->nettoyer();
        return $erreurs ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0:string,1:int} */
    private function simuler(string $code, array $client): array
    {
        $existant = PaiDossier::where('code_client', $code)->first();
        if (!$existant) {
            return ['sera créé', count($client['fichiers'])];
        }

        $empreintes = $existant->documents()->pluck('empreinte')->all();
        $nouveaux = collect($client['fichiers'])->filter(fn ($f) => !in_array(hash_file('sha256', $f['chemin']), $empreintes, true))->count();
        return ['existe déjà' . ($nouveaux ? ", {$nouveaux} document(s) à joindre" : ''), $nouveaux];
    }

    /** @return array{0:string,1:int} */
    private function importerClient(string $code, array $client, Utilisateurs $responsable, int $categorieId, Utilisateurs $createur, PaiDocumentService $documents): array
    {
        return DB::transaction(function () use ($code, $client, $responsable, $categorieId, $createur, $documents) {
            $dossier = PaiDossier::where('code_client', $code)->first();
            $cree = !$dossier;

            if ($cree) {
                $dossier = PaiDossier::create([
                    'titre' => $this->titreLibre($client['beneficiaire'], $code),
                    'nom_beneficiaire' => $client['beneficiaire'],
                    'code_client' => $code,
                    'responsable_secteur_id' => $responsable->id,
                    'categorie_id' => $categorieId,
                    'date_ouverture' => now()->toDateString(),
                    'cree_par_id' => $createur->id,
                ]);
            }

            $joints = 0;
            foreach ($client['fichiers'] as $fichier) {
                if ($documents->attacher($dossier, $fichier['chemin'], $fichier['nom'], $createur)) {
                    $joints++;
                }
            }

            return [$cree ? 'créé' : ($joints ? 'existait, documents ajoutés' : 'déjà à jour'), $joints];
        });
    }

    /** Titre unique (contrainte de pai_dossiers) : « PAI — Prénom NOM », suffixé du code client en cas d'homonyme. */
    private function titreLibre(string $beneficiaire, string $code): string
    {
        $titre = "PAI — {$beneficiaire}";
        return PaiDossier::where('titre', $titre)->exists() ? "{$titre} ({$code})" : $titre;
    }

    private function compteParDefaut(): ?Utilisateurs
    {
        if ($id = $this->option('defaut')) {
            return Utilisateurs::find((int) $id);
        }
        return Utilisateurs::whereHas('roles', fn ($q) => $q->whereIn('nom', ['Administrator', 'Super Administrateur']))->orderBy('id')->first();
    }

    /** @return array<string,string> code client => nom du responsable (les lignes vides sont ignorées) */
    private function lireResponsables(string $fichier): array
    {
        $resultat = [];
        $f = fopen($fichier, 'rb');
        $entete = true;
        while (($ligne = fgetcsv($f, 0, ';')) !== false) {
            if ($entete) {
                $entete = false;
                continue;
            }
            $code = strtoupper(trim(ltrim((string) ($ligne[0] ?? ''), "\xEF\xBB\xBF")));
            $nom = trim((string) ($ligne[1] ?? ''));
            if ($code !== '' && $nom !== '') {
                $resultat[$code] = $nom;
            }
        }
        fclose($f);
        return $resultat;
    }

    /** @return array<string,int[]> clé de nom normalisée => ids de comptes */
    private function indexerComptes(): array
    {
        $index = [];
        foreach (Utilisateurs::select('id', 'nom')->get() as $compte) {
            $index[$this->cleNom($compte->nom)][] = $compte->id;
        }
        return $index;
    }

    private function trouverCompte(string $nom, array $index): ?Utilisateurs
    {
        $ids = $index[$this->cleNom($nom)] ?? [];
        // Deux comptes homonymes : on ne devine pas, le dossier part sur le compte par défaut.
        return count($ids) === 1 ? Utilisateurs::find($ids[0]) : null;
    }

    /** « SALL Mamadou » et « Mamadou SALL » donnent la même clé (sans accents ni casse, mots triés). */
    private function cleNom(string $nom): string
    {
        $mots = preg_split('/[^a-z0-9]+/', strtolower(Str::ascii($nom)), -1, PREG_SPLIT_NO_EMPTY);
        sort($mots);
        return implode(' ', $mots);
    }

    /**
     * « ABOUBERK Micheline » → « Micheline ABOUBERK » : le nom (en majuscules,
     * en tête dans le classeur) passe après le prénom, comme dans le reste de
     * l'application (voir PaiController::storeAvecProtocole).
     */
    private function nomAffiche(string $brut): string
    {
        $mots = preg_split('/\s+/', trim($brut), -1, PREG_SPLIT_NO_EMPTY);
        $nbNom = 0;
        foreach ($mots as $mot) {
            if (mb_strtoupper($mot) === $mot && preg_match('/\p{L}/u', $mot)) {
                $nbNom++;
            } else {
                break;
            }
        }
        if ($nbNom === 0) {
            return implode(' ', $mots);
        }
        // Tout en majuscules (« MEBIAME MIKAEL ») : on ne peut pas distinguer, le premier mot est le nom.
        if ($nbNom === count($mots)) {
            $nbNom = 1;
        }
        return implode(' ', [...array_slice($mots, $nbNom), ...array_slice($mots, 0, $nbNom)]);
    }

    /**
     * @return array<string,array{beneficiaire:string,fichiers:array<int,array{nom:string,chemin:string}>}>
     */
    private function lireSource(string $source): array
    {
        if (is_file($source) && strtolower(pathinfo($source, PATHINFO_EXTENSION)) === 'zip') {
            return $this->lireZip($source);
        }
        if (is_dir($source)) {
            return $this->lireDossier($source);
        }
        throw new \RuntimeException("Source introuvable : {$source}");
    }

    private function lireDossier(string $racine): array
    {
        // Le classeur extrait peut contenir un niveau « PAI clients/ » de plus.
        $clients = [];
        foreach (glob(rtrim($racine, '/\\') . '/*', GLOB_ONLYDIR) ?: [] as $dossier) {
            $nom = $this->utf8(basename($dossier));
            if (!preg_match('/^(.+?)\s*-\s*(CLI\d{3,5})$/i', $nom, $m)) {
                if (is_dir($dossier)) {
                    foreach ($this->lireDossier($dossier) as $code => $c) {
                        $clients[$code] = $c;
                    }
                }
                continue;
            }
            $code = strtoupper($m[2]);
            foreach (glob($dossier . '/*') ?: [] as $fichier) {
                if (is_file($fichier) && $this->extensionAcceptee($fichier)) {
                    $clients[$code]['fichiers'][] = ['nom' => $this->utf8(basename($fichier)), 'chemin' => $fichier];
                }
            }
            if (isset($clients[$code])) {
                $clients[$code]['beneficiaire'] = $this->nomAffiche($m[1]);
                usort($clients[$code]['fichiers'], fn ($a, $b) => strcmp($a['nom'], $b['nom']));
            }
        }
        ksort($clients);
        return $clients;
    }

    private function lireZip(string $chemin): array
    {
        $zip = new ZipArchive();
        if ($zip->open($chemin) !== true) {
            throw new \RuntimeException("Zip illisible : {$chemin}");
        }

        $racine = sys_get_temp_dir() . '/pai_import_' . bin2hex(random_bytes(6));
        mkdir($racine, 0700, true);
        $this->temporaires[] = $racine;

        $clients = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $brut = $zip->getNameIndex($i, ZipArchive::FL_ENC_RAW);
            if ($brut === false || str_ends_with($brut, '/')) {
                continue;
            }
            // Les zips faits sous Windows nomment les fichiers en page de code
            // DOS (CP850) sauf drapeau UTF-8 : même décodage que lireDossier().
            $parties = explode('/', $this->utf8($brut));
            $fichier = array_pop($parties);
            $dossier = array_pop($parties);
            if (!$dossier || !preg_match('/^(.+?)\s*-\s*(CLI\d{3,5})$/i', $dossier, $m) || !$this->extensionAcceptee($fichier)) {
                continue;
            }

            $code = strtoupper($m[2]);
            $local = "{$racine}/" . ($i) . '.' . strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
            $flux = $zip->getStreamIndex($i);
            if ($flux === false) {
                throw new \RuntimeException("Entrée illisible dans le zip : {$fichier}");
            }
            file_put_contents($local, $flux);
            fclose($flux);

            $clients[$code]['beneficiaire'] = $this->nomAffiche($m[1]);
            $clients[$code]['fichiers'][] = ['nom' => $fichier, 'chemin' => $local];
        }
        $zip->close();

        foreach ($clients as &$client) {
            usort($client['fichiers'], fn ($a, $b) => strcmp($a['nom'], $b['nom']));
        }
        unset($client);
        ksort($clients);
        return $clients;
    }

    private function extensionAcceptee(string $nom): bool
    {
        return in_array(strtolower(pathinfo($nom, PATHINFO_EXTENSION)), PaiDocumentService::EXTENSIONS, true);
    }

    private function utf8(string $texte): string
    {
        return mb_check_encoding($texte, 'UTF-8') ? $texte : mb_convert_encoding($texte, 'UTF-8', 'CP850');
    }

    private function nettoyer(): void
    {
        foreach ($this->temporaires as $dossier) {
            foreach (glob($dossier . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dossier);
        }
        $this->temporaires = [];
    }
}
