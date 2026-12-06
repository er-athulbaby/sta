<?php

namespace App\Filament\Resources\Games\Pages;

use App\Enums\StaAction;
use App\Enums\StaArea;
use App\Enums\SubmissionStatus;
use App\Filament\Resources\Games\GameResource;
use App\Models\Comment;
use App\Models\GamePhase;
use App\Models\Phase2SportTotal;
use App\Models\Submission;
use App\Notifications\NewComment;
use App\Services\Phases\LongListChecks;
use App\Services\Phases\ShortListChecks;
use App\Services\Phases\SubmissionWorkflow;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

class SubmissionView extends Page
{
    use InteractsWithRecord;

    protected static string $resource = GameResource::class;

    protected string $view = 'filament.resources.games.pages.submission-view';

    public Submission $submission;

    public static function canAccess(array $parameters = []): bool
    {
        return StaArea::Submissions->can();
    }

    /** $submission is a model over HTTP (Livewire binds the typed property) and an id in Livewire tests. */
    public function mount(int|string $record, int|string|Submission $submission): void
    {
        $this->record = $this->resolveRecord($record);
        $this->submission = Submission::withoutGlobalScopes()->where('game_id', $this->record->getKey())
            ->findOrFail($submission instanceof Submission ? $submission->getKey() : $submission);
        NewComment::markRead(auth()->user(), $this->submission->id);
    }

    public function getPageClasses(): array
    {
        return [...parent::getPageClasses(), 'sta-canvas-page'];
    }

    public function getTitle(): string
    {
        return $this->submission->association->name.' – Phase '.$this->submission->phase.' · '.GamePhase::NAMES[$this->submission->phase];
    }

    /** @return Collection<int, array{sport: string, answer: string}> */
    public function phase1Rows(): Collection
    {
        $answers = $this->submission->answers()->get()->keyBy('game_sport_id');

        return $this->record->sportsFor($this->submission->association)
            ->map(fn ($gs) => ['sport' => $gs->sport->name, 'answer' => $answers->get($gs->id)?->answer->label() ?? 'No response', 'note' => $answers->get($gs->id)?->note]);
    }

    /** @return Collection<int, array{sport: string, event: string, count: int}> */
    public function phase2Rows(): Collection
    {
        $counts = $this->submission->numbers()->pluck('count', 'game_event_id');

        return $this->record->phase2SportsFor($this->submission->association)->flatMap(fn ($gs) => $gs->gameEvents->map(
            fn ($ge) => ['sport' => $gs->sport->name, 'event' => $ge->event->name, 'count' => (int) ($counts[$ge->id] ?? 0)]));
    }

    /** @return Collection<int, array{sport: string, male: ?int, female: ?int, gold: ?int, silver: ?int, bronze: ?int, expected_achievement: ?string}> */
    public function phase2SportTotals(): Collection
    {
        $totals = $this->submission->sportTotals()->get()->keyBy('game_sport_id');

        return $this->record->phase2SportsFor($this->submission->association)->map(fn ($gs) => ['sport' => $gs->sport->name,
            ...collect(Phase2SportTotal::DIGITS)->map(fn ($digits, $field) => $totals->get($gs->id)?->{$field})->all(),
            'expected_achievement' => $totals->get($gs->id)?->expected_achievement]);
    }

    /** @return list<string> e.g. "Judo: 2 male athletes (limit 1)" */
    public function overLimitLines(): array
    {
        return array_map(ShortListChecks::describe(...), app(ShortListChecks::class)->overLimits($this->submission));
    }

    /** @return list<string> problems with a submitted Short List, e.g. after the Long List was re-opened */
    public function shortListWarnings(): array
    {
        if ($this->submission->phase !== 4 || $this->submission->status !== SubmissionStatus::Submitted) {
            return [];
        }

        return app(ShortListChecks::class)->submitErrors($this->submission);
    }

    #[Unexposed]
    public function longListRows(): Collection
    {
        $checks = app(LongListChecks::class);

        return $checks->rows($this->submission, ...$checks->selection($this->submission));
    }

    /** @return Collection<int, Activity> */
    #[Unexposed]
    public function auditTrail(): Collection
    {
        return Activity::where('log_name', 'submission-'.$this->submission->id)->with('causer')->latest('id')->limit(200)->get();
    }

    /**
     * STA "Add remark" (Submissions: Save), here and on the game dashboard's phase cells. $submission(array $arguments)
     * resolves the submission; a published game's association gets a bell and an email.
     */
    public static function remarkAction(string $name, \Closure $submission): Action
    {
        $allowed = fn () => StaArea::Submissions->can(StaAction::Save);

        return Action::make($name)->label('Add remark')
            ->visible($allowed)
            ->schema([Textarea::make('body')->label('Remark (the association is notified by bell and email)')->required()->rows(4)->maxLength(5000)])
            ->modalSubmitActionLabel('Send remark')
            ->action(function (array $data, array $arguments) use ($submission, $allowed) {
                abort_unless($allowed(), 403);
                $s = $submission($arguments);
                Comment::post($s, auth()->user(), $data['body']);
                Notification::make()->success()->title($s->game->isPublished() ? 'Remark sent to the association' : 'Remark saved (not sent: the game is still a draft)')->send();
            });
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit')->label('Edit as STA')
                ->visible(fn () => StaArea::EditAsSta->can(StaAction::Save) && in_array($this->submission->phase, [1, 2, 3, 4], true))
                ->url(fn () => GameResource::getUrl('submission-edit-'.$this->submission->phase, ['record' => $this->record, 'submission' => $this->submission])),
            self::remarkAction('comment', fn () => $this->submission),
            // The edit-request notification lands here, so STA can act on it without going to the game dashboard.
            Action::make('reopenForEdit')->label('Re-open for editing')
                ->visible(fn () => $this->canReopen())
                ->modalHeading('Re-open for editing')
                ->modalDescription(fn () => 'The association can edit and submit again until the new deadline.'
                    .($this->submission->edit_request_reason ? ' Their request: "'.$this->submission->edit_request_reason.'"' : ''))
                ->schema([DateTimePicker::make('deadline')->label('New deadline')->required()->seconds(false)
                    ->default(fn () => now('Asia/Bahrain')->addDays(3)->setTime(23, 59)), TextInput::make('note')->maxLength(255)])
                ->modalSubmitActionLabel('Re-open')
                ->action(function (array $data) {
                    abort_unless($this->canReopen(), 403);
                    $this->workflowStep(fn () => app(SubmissionWorkflow::class)->reopen($this->submission, auth()->user(),
                        Carbon::parse($data['deadline'], 'Asia/Bahrain'), $data['note'] ?? null), 'Re-opened · '.$this->submission->association->name.' notified');
                }),
            Action::make('declineEditRequest')->label('Decline edit request')->color('gray')
                ->visible(fn () => $this->submission->edit_requested_at !== null && StaArea::Games->can(StaAction::Save))
                ->modalHeading('Decline edit request')
                ->schema([TextInput::make('note')->label('Note to the association')->required()->maxLength(255)])
                ->modalSubmitActionLabel('Decline request')
                ->action(function (array $data) {
                    abort_unless($this->submission->edit_requested_at !== null && StaArea::Games->can(StaAction::Save), 403);
                    $this->workflowStep(fn () => app(SubmissionWorkflow::class)->declineEdit($this->submission, auth()->user(), trim($data['note'])),
                        'Edit request declined · '.$this->submission->association->name.' notified');
                }),
        ];
    }

    /** Re-open needs Games › Save (as on the game dashboard) and a submitted entry. */
    private function canReopen(): bool
    {
        return StaArea::Games->can(StaAction::Save)
            && in_array($this->submission->status, [SubmissionStatus::Submitted, SubmissionStatus::AwaitingAssocAdmin], true);
    }

    private function workflowStep(callable $step, string $done): void
    {
        try {
            DB::transaction($step);
            Notification::make()->success()->title($done)->send();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
        }
        $this->submission->refresh();
    }
}
