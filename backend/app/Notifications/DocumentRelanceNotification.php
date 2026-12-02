<?php

namespace App\Notifications;

use App\Models\DocumentArchive;
use App\Notifications\Channels\WebPushChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Relance, à la main, d'un document qui attend une validation depuis trop
 * longtemps — bouton « Relancer » de la page « À traiter ». Distincte de
 * DocumentNeedsValidationNotification (« vient d'être soumis ») : ici on dit
 * clairement que c'est un rappel, et QUI le fait, pour ne jamais passer pour
 * un nouveau dépôt.
 */
class DocumentRelanceNotification extends Notification
{
    use Queueable;

    public function __construct(public DocumentArchive $document, public ?string $par = null, public ?string $message = null)
    {
    }

    public function via($notifiable): array
    {
        return ['database', 'broadcast', WebPushChannel::class];
    }

    public function toArray($notifiable): array
    {
        $extension = pathinfo($this->document->chemin_stockage_serveur ?? '', PATHINFO_EXTENSION);
        $titre = $this->document->titre_document;
        $details = ["« {$titre} » attend toujours une validation."];
        if ($this->message) {
            $details[] = ($this->par ? "{$this->par} : " : '') . $this->message;
        }

        return [
            'type' => 'a_valider',
            'titre' => 'Relance : document à valider',
            'message' => "« {$titre} » attend toujours une validation" . ($this->par ? " (relance de {$this->par})" : ''),
            'details' => $details,
            'lien' => "/view/{$this->document->id}/{$extension}",
            'document_id' => $this->document->id,
        ];
    }
}
