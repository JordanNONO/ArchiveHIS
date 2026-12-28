<?php

namespace App\Console\Commands;

use App\Models\PaiDossier;
use Illuminate\Console\Command;

/**
 * Remplit le protocole des dossiers PAI repris des clients (voir
 * pai:importer-clients) à partir d'un fichier JSON « code client → protocole »
 * produit par la lecture des PAI d'origine, pour que le responsable continue
 * dans l'éditeur de protocole au lieu de repartir d'une page blanche.
 *
 * Ne remplace jamais un protocole déjà rédigé (sauf --ecraser) : relançable
 * sans risque une fois que des responsables ont commencé à travailler.
 */
class ImporterProtocolesPai extends Command
{
    protected $signature = 'pai:importer-protocoles
        {fichier : JSON { "CLI0236": { ...protocole... }, ... }}
        {--a-blanc : Affiche ce qui serait fait, sans rien écrire}
        {--ecraser : Remplace aussi un protocole déjà présent}';

    protected $description = "Remplit le protocole des dossiers PAI clients à partir d'un fichier JSON";

    public function handle(): int
    {
        $fichier = (string) $this->argument('fichier');
        if (!is_file($fichier)) {
            $this->error("Fichier introuvable : {$fichier}");
            return self::FAILURE;
        }

        $protocoles = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($protocoles) || !$protocoles) {
            $this->error('Fichier JSON vide ou invalide.');
            return self::FAILURE;
        }

        $aBlanc = (bool) $this->option('a-blanc');
        $lignes = [];
        $erreurs = 0;

        foreach ($protocoles as $code => $protocole) {
            $dossier = PaiDossier::where('code_client', $code)->first();

            if (!$dossier) {
                $lignes[] = [$code, '—', 'dossier introuvable (importez d\'abord les clients)'];
                $erreurs++;
                continue;
            }
            if (!is_array($protocole) || !isset($protocole['beneficiaire']) || !is_array($protocole['beneficiaire'])) {
                $lignes[] = [$code, $dossier->nom_beneficiaire, 'protocole illisible, ignoré'];
                $erreurs++;
                continue;
            }
            if ($dossier->protocole && !$this->option('ecraser')) {
                $lignes[] = [$code, $dossier->nom_beneficiaire, 'déjà rédigé, laissé tel quel'];
                continue;
            }

            if (!$aBlanc) {
                $dossier->update([
                    'protocole' => $this->nettoyer($protocole, (string) $dossier->nom_beneficiaire),
                    'protocole_maj_le' => now(),
                    // Aucun utilisateur : ce n'est pas quelqu'un qui l'a rédigé, la fiche n'affichera pas de « par ».
                    'protocole_maj_par_id' => null,
                ]);
            }
            $lignes[] = [$code, $dossier->nom_beneficiaire, $aBlanc ? 'serait rempli' : 'rempli'];
        }

        $this->table(['Code', 'Bénéficiaire', 'Résultat'], $lignes);
        if ($erreurs) {
            $this->warn("{$erreurs} entrée(s) non traitée(s).");
        }
        return self::SUCCESS;
    }

    /** Retire les notes de lecture (non destinées à l'éditeur) et marque le protocole comme à relire. */
    private function nettoyer(array $protocole, string $nomDossier): array
    {
        unset($protocole['_doutes']);

        // Document sans identité lisible : on reprend celle du dossier (« Prénom NOM »), plutôt que des champs vides.
        $benef = $protocole['beneficiaire'];
        if (trim(($benef['nom'] ?? '') . ($benef['prenom'] ?? '')) === '' && trim($nomDossier) !== '') {
            $mots = preg_split('/\s+/', trim($nomDossier), -1, PREG_SPLIT_NO_EMPTY);
            $nbNom = 0;
            for ($i = count($mots) - 1; $i >= 0 && mb_strtoupper($mots[$i]) === $mots[$i]; $i--) {
                $nbNom++;
            }
            $nbNom = max(1, $nbNom);
            $protocole['beneficiaire']['nom'] = implode(' ', array_slice($mots, -$nbNom));
            $protocole['beneficiaire']['prenom'] = implode(' ', array_slice($mots, 0, -$nbNom));
        }

        $protocole['meta'] = array_merge(is_array($protocole['meta'] ?? null) ? $protocole['meta'] : [], ['importAutomatique' => true]);
        return $protocole;
    }
}
