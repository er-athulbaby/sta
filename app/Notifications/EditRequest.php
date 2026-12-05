<?php

namespace App\Notifications;

use App\Filament\Portal\Pages\Games;
use App\Filament\Resources\Games\GameResource;
use App\Models\GamePhase;
use App\Models\Submission;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * "Request to edit" a submitted entry: the association's request (to STA, $text = reason) or STA declining it
 * (to the association, $text = STA's note). Bell + email, like NewComment. STA grants a request by re-opening.
 */
class EditRequest extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Submission $submission, public string $text, public bool $declined = false) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->line($this->declined ? 'STA declined the request. Their note:' : 'Reason given:')
            ->line(NewComment::plainText($this->text))
            ->action($this->declined ? 'Open the phase page' : 'Open submission', $this->url());
    }

    /** The bell only sanitises HTML, so escape. */
    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->title(e($this->title()))
            ->body(e(Str::limit($this->text, 200)))
            ->icon('heroicon-o-pencil-square')
            ->actions([Action::make('open')->label('Open')->url($this->url())->markAsRead()])
            ->getDatabaseMessage() + ['submission_id' => $this->submission->id];
    }

    private function title(): string
    {
        $s = $this->submission;
        $what = "Phase {$s->phase} ".GamePhase::NAMES[$s->phase];

        return $this->declined
            ? "STA declined your request to edit {$what} for {$s->game->name}"
            : ($s->association->code ?: $s->association->name)." asks to edit {$what} for {$s->game->name}";
    }

    private function url(): string
    {
        $s = $this->submission;

        return $this->declined
            ? Games::phasePage($s->phase)::getUrl(['game' => $s->game_id], panel: 'portal', tenant: $s->association)
            : GameResource::getUrl('submission', ['record' => $s->game_id, 'submission' => $s->id], panel: 'admin');
    }
}
