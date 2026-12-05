<?php

namespace App\Filament\Portal\Concerns;

use App\Enums\Role;
use App\Enums\SubmissionStatus;
use App\Filament\Portal\Pages\Games;
use App\Jobs\GenerateLongListPdf;
use App\Jobs\GenerateShortListPdf;
use App\Models\Association;
use App\Models\Comment;
use App\Models\Game;
use App\Models\GamePhase;
use App\Models\Submission;
use App\Notifications\NewComment;
use App\Services\Phases\PhaseGate;
use App\Services\Phases\StaleSubmission;
use App\Services\Phases\SubmissionWorkflow;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Submission plumbing shared by the portal phase pages and the STA edit pages.
 * The phase state and save() come from App\Filament\Shared\Phases\EditsPhaseN.
 */
trait HandlesSubmission
{
    public Game $gameModel;

    public Submission $submission;

    #[Locked]
    public int $loadedVersion = 0;

    #[Locked]
    public ?string $readOnlyReason = null;

    /** Fills the phase state from $this->submission. */
    abstract protected function loadPhase(): void;

    /** Called before submit so unsaved changes go in. */
    abstract public function save(): void;

    protected function mountPortal(int|string $game, int $phase): void
    {
        $this->gameModel = Game::findOrFail($game);
        $tenant = Filament::getTenant();
        abort_unless($this->gameModel->isPublished() && $this->gameModel->isInvited($tenant) && $this->gameModel->phase($phase)->enabled, 404);
        $this->submission = Submission::for($this->gameModel, $tenant, $phase);
        $this->loadPhase();
        $this->refreshLoadedAt();
        NewComment::markRead(auth()->user(), $this->submission->id);
    }

    /** The Remarks card's reply box (portal only): association admins and editors answer STA's remarks. */
    public string $replyBody = '';

    public function reply(): void
    {
        // Tenant isolation: only the portal, only this association's own submission.
        abort_unless(filament()->getId() === 'portal' && $this->submission->association_id === Filament::getTenant()?->getKey()
            && auth()->user()->association_id === $this->submission->association_id, 403);
        // A reply answers STA: there must be an STA remark on this submission.
        abort_unless($this->submission->comments()->where('from_association', false)->exists(), 403);
        $this->validate(['replyBody' => ['required', 'string', 'max:5000']], [], ['replyBody' => 'reply']);
        $key = 'remark-reply:'.auth()->id();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages(['replyBody' => 'You have sent many replies in a short time. Please try again in '
                .ceil(RateLimiter::availableIn($key) / 60).' minutes.']);
        }
        RateLimiter::hit($key, 600); // 10 replies per user per 10 minutes
        Comment::post($this->submission, auth()->user(), trim($this->replyBody));
        $this->replyBody = '';
        Notification::make()->success()->title('Reply sent to STA')->send();
    }

    /** Spec 17: phase pages wear their phase colour; sta-canvas-page drops Filament's header and content spacing. */
    public function getPageClasses(): array
    {
        return ['sta-canvas-page', 'sta-ph-'.$this->submission->phase];
    }

    /** Canvas header bands: Phase2.dc.html (phases 1 and 2, with the stepper), LongList / ShortList.dc.html (phases 3 and 4). */
    public function getHeader(): ?View
    {
        return view($this->submission->phase <= 2 ? 'filament.portal.partials.phase-header' : 'filament.portal.partials.list-header',
            ['title' => $this->phaseHeadingTitle(), 'eventsScreen' => str_ends_with($this->getView(), 'phase3-events')]);
    }

    /**
     * Canvas "Preview PDF" (portal phases 3 and 4 only): saves the draft first while editable, then streams the PDF a submit
     * would produce for one sport (the first when none is given). Never on STA pages: their save() bumps the version and
     * regenerates the stored PDFs.
     */
    public function previewPdf(?int $gameSportId = null): ?StreamedResponse
    {
        if (filament()->getId() !== 'portal') {
            return null;
        }
        $job = match ($this->submission->phase) {
            3 => new GenerateLongListPdf($this->submission),
            4 => new GenerateShortListPdf($this->submission),
            default => abort(404),
        };
        if ($this->readOnlyReason === null) {
            $before = $this->loadedVersion;
            $this->save();
            if ($this->loadedVersion === $before) {
                return null; // save() halted or failed validation; its notification or errors are on screen
            }
        }
        $gs = $this->visibleSports()->firstWhere('id', $gameSportId) ?? $this->visibleSports()->first();
        $pdf = $job->output($gs?->id);

        return response()->streamDownload(function () use ($pdf) {
            echo $pdf;
        }, Str::slug(GamePhase::NAMES[$this->submission->phase].' '.$gs?->sport->name).'-preview.pdf', ['Content-Type' => 'application/pdf']);
    }

    protected function phaseHeadingTitle(): string
    {
        return GamePhase::NAMES[$this->submission->phase];
    }

    public function getBreadcrumbs(): array
    {
        return [Games::getUrl() => 'Games', $this->gameModel->name];
    }

    protected function association(): Association
    {
        return Filament::getTenant();
    }

    /** Why the current user may not edit; associations follow the phase gate. STA pages override this. */
    protected function editDenialReason(Submission $s): ?string
    {
        return app(PhaseGate::class)->denialReason($s);
    }

    protected function refreshLoadedAt(): void
    {
        $this->submission->refresh();
        $this->loadedVersion = (int) $this->submission->lock_version;
        $this->readOnlyReason = $this->editDenialReason($this->submission);
    }

    /** Status/phase checks; call before validating input. */
    protected function guardEditable(): void
    {
        if ($reason = $this->editDenialReason($this->submission->fresh())) {
            Notification::make()->danger()->title($reason)->send();
            throw new Halt;
        }
    }

    /** Call FIRST inside the save's DB::transaction: atomically claims the loaded version, else halts (rolling back). */
    protected function claimOrHalt(): void
    {
        try {
            app(PhaseGate::class)->assertFresh($this->submission, $this->loadedVersion);
        } catch (StaleSubmission $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            throw new Halt;
        }
    }

    /** Spec 16.6: Save as draft beside Submit; a draft is never submitted. */
    protected function saveDraftAction(): Action
    {
        return Action::make('saveDraft')->label('Save as draft')->color('gray')
            ->visible(fn () => $this->readOnlyReason === null)
            ->action(fn () => $this->save());
    }

    protected function submitAction(): Action
    {
        return Action::make('submit')->label(fn () => auth()->user()->role === Role::AssocAdmin ? 'Submit to STA' : 'Send for approval')
            ->requiresConfirmation()->visible(fn () => $this->readOnlyReason === null)
            ->action(fn () => $this->runWorkflow(function () {
                $before = $this->loadedVersion;
                $this->save();
                if ($this->loadedVersion === $before) {
                    throw new Halt; // save() halted (stale or closed); do not submit
                }

                return app(SubmissionWorkflow::class)->submit($this->submission->fresh(), auth()->user());
            }));
    }

    protected function approveAction(): Action
    {
        return Action::make('approve')->label('Approve and submit to STA')->requiresConfirmation()->color('success')
            ->visible(fn () => auth()->user()->role === Role::AssocAdmin && $this->submission->status === SubmissionStatus::AwaitingAssocAdmin)
            ->action(fn () => $this->runWorkflow(fn () => app(SubmissionWorkflow::class)->approve($this->submission->fresh(), auth()->user())));
    }

    /** Portal "Request to edit" on a submitted entry (admin or editor): STA grants it by re-opening, or declines it. Rendered by phase-top. */
    public function requestEditAction(): Action
    {
        $allowed = fn () => filament()->getId() === 'portal' && $this->submission->status === SubmissionStatus::Submitted
            && $this->submission->edit_requested_at === null && auth()->user()->association_id === $this->submission->association_id;

        return Action::make('requestEdit')->label('Request to edit')->color('gray')
            ->visible($allowed)
            ->modalHeading('Request to edit this entry')
            ->modalDescription('STA is notified. If they agree, they re-open the entry for you.')
            ->schema([Textarea::make('reason')->label('Reason')->required()->rows(4)->maxLength(1000)])
            ->modalSubmitActionLabel('Send request')
            ->action(function (array $data) use ($allowed) {
                abort_unless($allowed(), 403);
                try {
                    $this->submission = app(SubmissionWorkflow::class)->requestEdit($this->submission->fresh(), auth()->user(), trim($data['reason']));
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

                    return;
                }
                $this->refreshLoadedAt();
                Notification::make()->success()->title('Edit request sent to STA')->send();
            });
    }

    protected function returnAction(): Action
    {
        return Action::make('return')->label('Return to draft')->color('gray')->requiresConfirmation()
            ->visible(fn () => auth()->user()->role === Role::AssocAdmin && $this->submission->status === SubmissionStatus::AwaitingAssocAdmin)
            ->action(fn () => $this->runWorkflow(fn () => app(SubmissionWorkflow::class)->returnToDraft($this->submission->fresh(), auth()->user())));
    }

    private function runWorkflow(callable $step): void
    {
        try {
            $this->submission = $step();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return;
        }
        $this->refreshLoadedAt();
        Notification::make()->success()->title('Saved — status: '.$this->submission->status->label())->send();
    }
}
