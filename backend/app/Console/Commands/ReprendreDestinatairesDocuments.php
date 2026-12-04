<?php

namespace App\Console\Commands;

use App\Models\DocumentArchive;
use App\Services\DestinatairesNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reprise des documents et courriers déposés AVANT l'enregistrement des personnes
 * « prévenues » (table document_destinataires).
 *
 * À l'époque, ces personnes n'étaient connues que par la notification reçue au
 * dépôt. On la relit : les comptes qui l'ont reçue, moins ceux que la règle
 * automatique (valideurs, admins) aurait prévenus de toute façon, sont les
 * personnes choisies à la main — on les enregistre, et elles retrouvent ces
 * documents dans « Ce qui me concerne » (page À traiter).
 *
 * Ne touche qu'aux documents sans aucune personne enregistrée : sans danger à
 * relancer. `--simuler` affiche ce qui serait fait sans rien écrire.
 */
class ReprendreDestinatairesDocuments extends Command
{
    protected $signature = 'documents:reprendre-destinataires {--simuler : Affiche sans enregistrer}';

    protected $description = "Retrouve les personnes prévenues au dépôt des anciens documents et courriers (depuis leurs notifications)";

    /** Une notification de dépôt part dans les minutes qui suivent la création (file d'attente comprise). */
    private const FENETRE_MINUTES = 30;

    public function handle(DestinatairesNotification $destinataires): int
    {
        $simuler = (bool) $this->option('simuler');
        $documents = 0;
        $liens = 0;

        DocumentArchive::query()
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('document_destinataires')
                ->whereColumn('document_destinataires.document_archive_id', 'document_archives.id'))
            ->orderBy('id')
            ->chunkById(200, function ($lot) use ($destinataires, $simuler, &$documents, &$liens) {
                $notifications = DB::table('notifications')
                    ->whereIn('type', [
                        \App\Notifications\DocumentNeedsValidationNotification::class,
                        \App\Notifications\DocumentArchiveInfoNotification::class,
                    ])
                    ->whereRaw("json_extract(data, '$.document_id') in (" . $lot->pluck('id')->implode(',') . ')')
                    ->get(['type', 'notifiable_id', 'data', 'created_at'])
                    ->groupBy(fn ($n) => (int) (json_decode($n->data, true)['document_id'] ?? 0));

                foreach ($lot as $document) {
                    $recues = $notifications->get($document->id);
                    if (!$recues) {
                        continue;
                    }
                    $depot = $document->created_at;
                    $recues = $recues->filter(fn ($n) => $n->created_at
                        && \Carbon\Carbon::parse($n->created_at)->between($depot->copy()->subMinute(), $depot->copy()->addMinutes(self::FENETRE_MINUTES)));
                    if ($recues->isEmpty()) {
                        continue;
                    }

                    $type = $recues->contains(fn ($n) => $n->type === \App\Notifications\DocumentArchiveInfoNotification::class) ? 'archive_info' : 'a_valider';
                    $parRegle = $destinataires->resoudre($type, $destinataires->contexteDocument($document), [$document->utilisateur_id])
                        ->pluck('utilisateur.id');
                    $choisis = $recues->pluck('notifiable_id')->map(fn ($id) => (int) $id)->unique()
                        ->diff($parRegle)->reject(fn ($id) => $id === (int) $document->utilisateur_id)->values();
                    if ($choisis->isEmpty()) {
                        continue;
                    }

                    $documents++;
                    $liens += $choisis->count();
                    if (!$simuler) {
                        $document->destinataires()->syncWithoutDetaching($choisis->all());
                    }
                }
            });

        $this->info(($simuler ? '[simulation] ' : '') . "{$documents} document(s) ou courrier(s) repris, {$liens} personne(s) prévenue(s) retrouvée(s).");

        return self::SUCCESS;
    }
}
