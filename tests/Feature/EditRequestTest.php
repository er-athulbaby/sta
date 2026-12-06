<?php

use App\Enums\PhaseStatus;
use App\Enums\StaPermission;
use App\Enums\SubmissionStatus;
use App\Filament\Portal\Pages\Phase1Entry;
use App\Filament\Resources\Games\Pages\GameDashboard;
use App\Filament\Resources\Games\Pages\SubmissionView;
use App\Models\Association;
use App\Models\Game;
use App\Models\Submission;
use App\Models\User;
use App\Notifications\DeadlineChanged;
use App\Notifications\EditRequest;
use App\Services\Phases\SubmissionWorkflow;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->assoc = Association::factory()->create(['code' => 'BWF', 'name' => 'Bahrain Weightlifting Federation']);
    $this->game = Game::factory()->create(['name' => 'Asian Indoor Games']);
    $this->game->associations()->attach($this->assoc);
    $this->game->phase(1)->update(['enabled' => true, 'status' => PhaseStatus::Open, 'deadline' => now()->addWeek()]);
    $this->sub = Submission::for($this->game, $this->assoc, 1);
    $this->sub->update(['status' => SubmissionStatus::Submitted]);
    $this->admin = User::factory()->assocAdmin($this->assoc)->create();
    $this->editor = User::factory()->assocEditor($this->assoc)->create();
    $this->sta = grantSta(User::factory()->sta()->create(), StaPermission::ViewSubmissions, StaPermission::ManageGames);
    $this->outsider = User::factory()->sta()->create(); // no Submissions access
    $this->super = User::factory()->superAdmin()->create();
});

function requestEdit(User $as, string $reason = 'Wrong sport ticked')
{
    actingInPortal($as);

    return livewire(Phase1Entry::class, ['game' => test()->game->id])->callAction('requestEdit', ['reason' => $reason]);
}

it('lets an association editor request an edit on a submitted entry; STA with Submissions access get bell + email', function () {
    Notification::fake();
    requestEdit($this->editor)->assertHasNoActionErrors()->assertSee('waiting for STA')->assertDontSee('Request to edit');

    $s = $this->sub->fresh();
    expect($s->edit_requested_at)->not->toBeNull()->and($s->edit_requested_by)->toBe($this->editor->id)
        ->and($s->edit_request_reason)->toBe('Wrong sport ticked')
        ->and(Activity::where('log_name', 'submission-'.$s->id)->latest('id')->first()->properties['attributes'])->toHaveKey('edit_request_reason');
    Notification::assertSentTo([$this->sta, $this->super], EditRequest::class, fn ($n, $channels) => $channels === ['database', 'mail']);
    Notification::assertNotSentTo([$this->outsider, $this->admin, $this->editor], EditRequest::class);

    $db = (new EditRequest($s, 'Wrong sport ticked'))->toDatabase($this->sta);
    expect($db['title'])->toBe('BWF asks to edit Phase 1 Entry by Sport for Asian Indoor Games')
        ->and($db['actions'][0]['url'])->toContain("/admin/games/{$this->game->id}/submissions/{$s->id}");
});

it('requires a reason of at most 1000 characters', function () {
    requestEdit($this->admin, '')->assertHasActionErrors(['reason' => 'required']);
    requestEdit($this->admin, str_repeat('x', 1001))->assertHasActionErrors(['reason' => 'max']);
    expect($this->sub->fresh()->edit_requested_at)->toBeNull();
});

it('offers no request on a draft entry, and the workflow refuses one', function () {
    $this->sub->update(['status' => SubmissionStatus::Draft]);
    actingInPortal($this->admin);
    livewire(Phase1Entry::class, ['game' => $this->game->id])->assertActionHidden('requestEdit')->assertDontSee('Request to edit');

    expect(fn () => app(SubmissionWorkflow::class)->requestEdit($this->sub->fresh(), $this->admin, 'x'))->toThrow(ValidationException::class);
});

it('blocks a second request while one is open', function () {
    Notification::fake();
    requestEdit($this->admin)->assertHasNoActionErrors();
    actingInPortal($this->editor);
    livewire(Phase1Entry::class, ['game' => $this->game->id])->assertActionHidden('requestEdit');

    expect(fn () => app(SubmissionWorkflow::class)->requestEdit($this->sub->fresh(), $this->editor, 'again'))->toThrow(ValidationException::class);
    expect($this->sub->fresh()->edit_requested_by)->toBe($this->admin->id);
});

it('refuses a request from another association', function () {
    $other = Association::factory()->create();
    $stranger = User::factory()->assocAdmin($other)->create();

    expect(fn () => app(SubmissionWorkflow::class)->requestEdit($this->sub->fresh(), $stranger, 'x'))->toThrow(ValidationException::class);
});

it('flags the request on the dashboard and the submission view', function () {
    Notification::fake();
    app(SubmissionWorkflow::class)->requestEdit($this->sub->fresh(), $this->admin, 'Need to add a lifter');
    actingInAdmin($this->sta);

    livewire(GameDashboard::class, ['record' => $this->game->getRouteKey()])
        ->assertSee('Edit requested')->assertSee('Edit requested: Need to add a lifter')
        ->assertSee("mountAction('reopen', { association: {$this->assoc->id}, phase: 1 })")
        ->assertSee("mountAction('declineEdit', { association: {$this->assoc->id}, phase: 1 })");
    livewire(SubmissionView::class, ['record' => $this->game->getRouteKey(), 'submission' => $this->sub])
        ->assertSee('Need to add a lifter')->assertSee($this->admin->name);
});

it('clears the request when STA re-opens, making the entry editable', function () {
    Notification::fake();
    app(SubmissionWorkflow::class)->requestEdit($this->sub->fresh(), $this->admin, 'Need to add a lifter');
    actingInAdmin($this->sta);

    livewire(GameDashboard::class, ['record' => $this->game->getRouteKey()])
        ->callAction('reopen', ['deadline' => now()->addDays(3)->format('Y-m-d H:i')], ['association' => $this->assoc->id, 'phase' => 1])
        ->assertHasNoActionErrors()->assertDontSee('Edit requested');

    $s = $this->sub->fresh();
    expect($s->status)->toBe(SubmissionStatus::Draft)->and($s->edit_requested_at)->toBeNull()->and($s->edit_request_reason)->toBeNull();
    Notification::assertSentTo($this->admin, DeadlineChanged::class);

    actingInPortal($this->admin);
    livewire(Phase1Entry::class, ['game' => $this->game->id])->assertSet('readOnlyReason', null)->assertDontSee('waiting for STA');
});

it('declines the request with a note: cleared, audited, the association notified', function () {
    Notification::fake();
    app(SubmissionWorkflow::class)->requestEdit($this->sub->fresh(), $this->admin, 'Need to add a lifter');
    actingInAdmin($this->sta);

    livewire(GameDashboard::class, ['record' => $this->game->getRouteKey()])
        ->callAction('declineEdit', ['note' => 'Too late, the list is final'], ['association' => $this->assoc->id, 'phase' => 1])
        ->assertHasNoActionErrors();

    $s = $this->sub->fresh();
    expect($s->edit_requested_at)->toBeNull()->and($s->status)->toBe(SubmissionStatus::Submitted)
        ->and(Activity::where('log_name', 'submission-'.$s->id)->where('event', 'edit request declined')->sole()->properties['attributes']['decline_note'])
        ->toBe('Too late, the list is final');
    Notification::assertSentTo([$this->admin, $this->editor], EditRequest::class,
        fn ($n, $channels) => $n->declined && $n->text === 'Too late, the list is final' && $channels === ['database', 'mail']);

    // The association may ask again.
    requestEdit($this->editor, 'Please reconsider')->assertHasNoActionErrors();
});

it('hides Decline from STA users without Games save, and refuses it', function () {
    Notification::fake();
    app(SubmissionWorkflow::class)->requestEdit($this->sub->fresh(), $this->admin, 'x');
    $viewer = grantSta(User::factory()->sta()->create(), StaPermission::ViewSubmissions);
    actingInAdmin($viewer);

    livewire(GameDashboard::class, ['record' => $this->game->getRouteKey()])
        ->assertDontSee('Decline edit request')->assertActionHidden('declineEdit');
    expect($this->sub->fresh()->edit_requested_at)->not->toBeNull();
});

it('lets STA re-open from the submission view the notification opens, even after the deadline passed', function () {
    Notification::fake();
    requestEdit($this->editor);
    $this->game->phase(1)->update(['deadline' => now()->subDay()]); // overdue, as on the live report
    actingInAdmin($this->sta);

    livewire(SubmissionView::class, ['record' => $this->game->getRouteKey(), 'submission' => $this->sub])
        ->assertSee('Re-open for editing')->assertSee('Decline edit request')
        ->callAction('reopenForEdit') // the default new deadline (3 days ahead) is enough
        ->assertHasNoActionErrors()->assertNotified('Re-opened · Bahrain Weightlifting Federation notified')
        ->assertDontSee('Decline edit request');

    $s = $this->sub->fresh();
    expect($s->status)->toBe(SubmissionStatus::Draft)->and($s->edit_requested_at)->toBeNull()
        ->and($s->deadline_override->isFuture())->toBeTrue();
    actingInPortal($this->editor);
    livewire(Phase1Entry::class, ['game' => $this->game->id])->assertSet('readOnlyReason', null);
});

it('lets STA decline from the submission view', function () {
    Notification::fake();
    requestEdit($this->editor);
    actingInAdmin($this->sta);

    livewire(SubmissionView::class, ['record' => $this->game->getRouteKey(), 'submission' => $this->sub])
        ->callAction('declineEditRequest', ['note' => 'Too late'])->assertNotified('Edit request declined · Bahrain Weightlifting Federation notified');

    expect($this->sub->fresh()->edit_requested_at)->toBeNull()->and($this->sub->fresh()->status)->toBe(SubmissionStatus::Submitted);
});

it('hides Re-open and Decline on the submission view from STA without Games save', function () {
    requestEdit($this->editor);
    actingInAdmin(grantSta(User::factory()->sta()->create(), StaPermission::ViewSubmissions));

    livewire(SubmissionView::class, ['record' => $this->game->getRouteKey(), 'submission' => $this->sub])
        ->assertActionHidden('reopenForEdit')->assertActionHidden('declineEditRequest')->assertDontSee('Re-open for editing');
});
