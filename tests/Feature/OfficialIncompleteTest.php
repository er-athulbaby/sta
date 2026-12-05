<?php

use App\Enums\EventGender;
use App\Enums\PersonGender;
use App\Enums\PhaseStatus;
use App\Enums\SubmissionStatus;
use App\Filament\Portal\Pages\Phase3Entry;
use App\Models\Association;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Game;
use App\Models\GameEvent;
use App\Models\GameSport;
use App\Models\Person;
use App\Models\Sport;
use App\Models\Submission;
use App\Models\User;
use App\Services\Phases\LongListChecks;
use App\Services\Phases\SubmissionWorkflow;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

// Team officials are never flagged or held back for incomplete details in the game phases; the registry still shows them.
beforeEach(function () {
    Notification::fake();
    Bus::fake();
    Storage::fake(config('filesystems.private'));
    $this->assoc = Association::factory()->create(['code' => 'BJF']);
    $this->game = Game::factory()->create(['name' => 'Gulf Games']);
    $this->game->associations()->attach($this->assoc);
    $this->game->phase(3)->update(['enabled' => true, 'status' => PhaseStatus::Open, 'deadline' => now()->addWeek()]);
    $this->judo = GameSport::factory()->create(['game_id' => $this->game->id,
        'sport_id' => Sport::factory()->create(['association_id' => $this->assoc->id, 'name' => 'Judo'])->id]);
    $this->m60 = GameEvent::factory()->create(['game_id' => $this->game->id, 'game_sport_id' => $this->judo->id,
        'event_id' => Event::factory()->create(['sport_id' => $this->judo->sport_id, 'name' => 'Men -60kg', 'gender' => EventGender::Men])->id]);
    $this->sub = Submission::for($this->game, $this->assoc, 3);
    // Draft official: no passport, no scan, no photo.
    $this->coach = Person::factory()->official()->create(['association_id' => $this->assoc->id, 'first_name' => 'Coach', 'last_name' => 'Karim',
        'passport_no' => null, 'passport_expiry' => null]);
    $this->admin = User::factory()->assocAdmin($this->assoc)->create();
    actingInPortal($this->admin);
});

it('keeps the registry meaning of incomplete but never flags an official in the game phases', function () {
    expect($this->coach->missingFields())->toContain('Passport number', 'Passport scan')
        ->and($this->coach->entryMissingFields())->toBe([])
        ->and(app(LongListChecks::class)->warnings($this->game, $this->coach, []))->not->toContain('Passport scan missing.');
});

it('adds an incomplete official to the Long List without warnings and submits it', function () {
    livewire(Phase3Entry::class, ['game' => $this->game->id])
        ->call('openPanel', 'official')->assertDontSee('Incomplete')
        ->call('openAdd', $this->coach->id)
        ->set('adding.function', 'Head Coach')
        ->call('confirmAdd')->assertHasNoErrors()->assertSet('adding', null)
        ->assertDontSee('Incomplete')->assertDontSee('Missing:')->assertSee('Warnings (0)');

    $entry = Entry::sole();
    expect($entry->person_id)->toBe($this->coach->id)->and($entry->passport_confirmed_at)->toBeNull()
        ->and(app(LongListChecks::class)->submitErrors($this->sub))->toBe([])
        ->and(app(SubmissionWorkflow::class)->submit($this->sub->fresh(), $this->admin)->status)->toBe(SubmissionStatus::Submitted);
});

it('still blocks submit for an incomplete athlete', function () {
    $ali = Person::factory()->create(['association_id' => $this->assoc->id, 'first_name' => 'Ali', 'last_name' => 'Sami', 'gender' => PersonGender::Male]);
    Entry::create(['submission_id' => $this->sub->id, 'person_id' => $ali->id, 'game_event_id' => $this->m60->id, 'game_sport_id' => $this->judo->id]);
    Entry::create(['submission_id' => $this->sub->id, 'person_id' => $this->coach->id, 'game_sport_id' => $this->judo->id]);

    expect(app(LongListChecks::class)->submitErrors($this->sub))->toHaveCount(1)
        ->and(fn () => app(SubmissionWorkflow::class)->submit($this->sub, $this->admin))
        ->toThrow(ValidationException::class, 'Ali Sami is incomplete:');
});
