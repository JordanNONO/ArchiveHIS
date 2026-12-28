<?php

namespace App\Services;

use App\Models\PaiDocument;
use App\Models\PaiDossier;
use App\Models\Utilisateurs;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Stockage des documents joints aux dossiers PAI, partagé par l'envoi depuis
 * la fiche (PaiController) et l'import des PAI clients (commande
 * pai:importer-clients) : même chemin, même dédoublonnage.
 */
class PaiDocumentService
{
    public const EXTENSIONS = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];

    /**
     * Joint le fichier au dossier. Renvoie null si ce même contenu y est déjà
     * (rien n'est alors écrit), sinon le document créé. $paiOrigine : c'est le
     * PAI d'origine du bénéficiaire (repris à l'import), pas une pièce annexe.
     */
    public function attacher(PaiDossier $dossier, string $cheminLocal, string $nomOriginal, ?Utilisateurs $auteur = null, bool $paiOrigine = false): ?PaiDocument
    {
        $extension = strtolower(pathinfo($nomOriginal, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, true)) {
            throw new RuntimeException("Format non accepté : {$nomOriginal}");
        }

        $empreinte = hash_file('sha256', $cheminLocal);
        if ($empreinte === false) {
            throw new RuntimeException("Fichier illisible : {$nomOriginal}");
        }
        if ($dossier->documents()->where('empreinte', $empreinte)->exists()) {
            return null;
        }

        $disque = Storage::disk(config('filesystems.document_disk'));
        $chemin = "pai/{$dossier->id}/" . substr($empreinte, 0, 16) . ".{$extension}";

        $flux = fopen($cheminLocal, 'rb');
        if ($flux === false) {
            throw new RuntimeException("Fichier illisible : {$nomOriginal}");
        }
        try {
            $ecrit = $disque->put($chemin, $flux);
        } finally {
            fclose($flux);
        }
        if (!$ecrit) {
            throw new RuntimeException("Écriture impossible sur le disque des documents : {$nomOriginal}");
        }

        return $dossier->documents()->create([
            'chemin' => $chemin,
            'nom_original' => $nomOriginal,
            'taille' => filesize($cheminLocal) ?: 0,
            'empreinte' => $empreinte,
            'pai_origine' => $paiOrigine,
            'ajoute_par_id' => $auteur?->id,
        ]);
    }

    public function supprimer(PaiDocument $document): void
    {
        Storage::disk(config('filesystems.document_disk'))->delete($document->chemin);
        $document->delete();
    }
}
