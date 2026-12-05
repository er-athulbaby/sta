<?php

use App\Enums\EventGender;
use App\Enums\PhaseStatus;
use App\Enums\SubmissionStatus;
use App\Filament\Portal\Pages\Phase4Entry;
use App\Jobs\GenerateLongListPdf;
use App\Jobs\GenerateShortListPdf;
use App\Models\Association;
use App\Models\Event;
use App\Models\Game;
use App\Models\GameEvent;
use App\Models\GameSport;
use App\Models\Person;
use App\Models\Sport;
use App\Models\Submission;
use App\Models\User;
use App\Services\Phases\SubmissionWorkflow;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Storage::fake(config('filesystems.private'));
    $this->assoc = Association::factory()->create(['code' => 'BJF', 'name' => 'Bahrain Judo Federation']);
    $this->game = Game::factory()->create(['name' => 'Asian Indoor Games']);
    $this->game->associations()->attach($this->assoc);
    $this->judo = GameSport::factory()->create(['game_id' => $this->game->id,
        'sport_id' => Sport::factory()->create(['association_id' => $this->assoc->id, 'name' => 'Judo'])->id]);
    $this->m60 = GameEvent::factory()->create(['game_id' => $this->game->id, 'game_sport_id' => $this->judo->id,
        'event_id' => Event::factory()->create(['sport_id' => $this->judo->sport_id, 'name' => 'Men -60kg', 'gender' => EventGender::Men])->id]);
    $this->ali = Person::factory()->create(['association_id' => $this->assoc->id, 'first_name' => 'Ali', 'last_name' => 'Hasan']);
    $this->p4 = Submission::for($this->game, $this->assoc, 4); // no submitted Long List yet: nothing preloaded
    $this->p4->entries()->create(['person_id' => $this->ali->id, 'game_event_id' => $this->m60->id, 'game_sport_id' => $this->judo->id]);
    $this->p4->update(['status' => SubmissionStatus::Submitted, 'reference_no' => 'BJF-G001-P4-R1', 'revision' => 1,
        'justification' => 'Two medal chances']);
});

it('stores one Short List PDF per sport, keyed by game sport', function () {
    (new GenerateShortListPdf($this->p4))->handle();

    $path = "submissions/BJF-G001-P4-R1/{$this->judo->id}-judo-short-list.pdf";
    expect($this->p4->fresh()->pdf_paths)->toBe([$this->judo->id => $path])
        ->and(substr(Storage::disk(config('filesystems.private'))->get($path), 0, 4))->toBe('%PDF');
});

it('titles it Short List and passes the justification and the Long List columns', function () {
    $captured = null;
    view()->composer('pdf.long-list', function ($v) use (&$captured) {
        $captured = $v->getData();
    });

    (new GenerateShortListPdf($this->p4))->handle();

    expect($captured['title'])->toBe('Short List — Judo')->and($captured['justification'])->toBe('Two medal chances')
        ->and(collect($captured['athletes'])->pluck('name')->all())->toBe(['Ali Hasan']);
});

it('keeps the Long List PDF titled Long List', function () {
    $p3 = Submission::for($this->game, $this->assoc, 3);
    $p3->update(['status' => SubmissionStatus::Submitted, 'reference_no' => 'BJF-G001-P3-R1', 'revision' => 1]);
    $captured = null;
    view()->composer('pdf.long-list', function ($v) use (&$captured) {
        $captured = $v->getData();
    });

    (new GenerateLongListPdf($p3))->handle();

    expect($captured['title'])->toBe('Long List — Judo')->and($p3->fresh()->pdf_paths)->toBe([$this->judo->id => "submissions/BJF-G001-P3-R1/{$this->judo->id}-judo-long-list.pdf"]);
});

it('prints the title and the justification', function () {
    $html = view('pdf.long-list', [
        'game' => $this->game, 'association' => $this->assoc, 'athleteItems' => [], 'athletes' => [], 'officials' => [], 'officialItems' => [],
        'referenceNo' => 'BJF-G001-P4-R1', 'declaration' => 'I confirm.', 'nocLogo' => null, 'gameLogo' => null,
        'title' => 'Short List', 'justification' => 'Two medal chances', 'summary' => ['male' => 3, 'female' => 2, 'officials' => 1],
    ])->render();

    expect($html)->toContain('Short List')->toContain('Justification')->toContain('Two medal chances')->toContain('Athletes Male <strong>3</strong>')->toContain('Athletes Female <strong>2</strong>')->toContain('Athletes Total <strong>5</strong>')->not->toContain('Long List');
});

it('is dispatched when a Short List is finalised', function () {
    Bus::fake([GenerateShortListPdf::class, GenerateLongListPdf::class]);
    Notification::fake();
    Submission::for($this->game, $this->assoc, 3)->update(['status' => SubmissionStatus::Submitted]);
    $this->game->phase(4)->update(['enabled' => true, 'status' => PhaseStatus::Open, 'deadline' => now()->addWeek()]);
    $this->p4->entries()->delete();
    $this->p4->update(['status' => SubmissionStatus::Draft]);

    app(SubmissionWorkflow::class)->submit($this->p4->fresh(), User::factory()->assocAdmin($this->assoc)->create());

    Bus::assertDispatched(GenerateShortListPdf::class);
    Bus::assertNotDispatched(GenerateLongListPdf::class);
});

it('offers the download on the phase 4 page once submitted', function () {
    $this->game->phase(4)->update(['enabled' => true, 'status' => PhaseStatus::Open, 'deadline' => now()->addWeek()]);
    $this->p4->update(['pdf_paths' => [$this->judo->id => 'submissions/BJF-G001-P4-R1/1-judo-short-list.pdf']]);
    actingInPortal(User::factory()->assocAdmin($this->assoc)->create());

    livewire(Phase4Entry::class, ['game' => $this->game->id])->assertSee('View Short List PDF · Judo');
});

it('gives a two-sport association one Short List PDF per sport with only that sport, its events and its over-limit lines', function () {
    $this->judo->update(['p4_max_men' => 0]);
    $karate = GameSport::factory()->create(['game_id' => $this->game->id, 'p4_max_officials' => 0,
        'sport_id' => Sport::factory()->create(['association_id' => $this->assoc->id, 'name' => 'Karate'])->id]);
    $kata = GameEvent::factory()->create(['game_id' => $this->game->id, 'game_sport_id' => $karate->id,
        'event_id' => Event::factory()->create(['sport_id' => $karate->sport_id, 'name' => 'Kata', 'gender' => EventGender::Mixed])->id]);
    $kumite = GameEvent::factory()->create(['game_id' => $this->game->id, 'game_sport_id' => $karate->id,
        'event_id' => Event::factory()->create(['sport_id' => $karate->sport_id, 'name' => 'Kumite', 'gender' => EventGender::Men])->id]);
    $omar = Person::factory()->create(['association_id' => $this->assoc->id, 'first_name' => 'Omar', 'last_name' => 'Saleh']);
    $coach = Person::factory()->official()->create(['association_id' => $this->assoc->id, 'first_name' => 'Coach', 'last_name' => 'Karim']);
    foreach ([$kata, $kumite] as $ge) {
        $this->p4->entries()->create(['person_id' => $omar->id, 'game_event_id' => $ge->id, 'game_sport_id' => $karate->id]);
    }
    $this->p4->entries()->create(['person_id' => $coach->id, 'game_event_id' => null, 'game_sport_id' => $karate->id]);
    $captured = [];
    view()->composer('pdf.long-list', function ($v) use (&$captured) {
        $captured[$v->getData()['title']] = $v->getData();
    });

    (new GenerateShortListPdf($this->p4))->handle();

    expect($this->p4->fresh()->pdf_paths)->toBe([
        $this->judo->id => "submissions/BJF-G001-P4-R1/{$this->judo->id}-judo-short-list.pdf",
        $karate->id => "submissions/BJF-G001-P4-R1/{$karate->id}-karate-short-list.pdf",
    ]);
    $judo = $captured['Short List — Judo'];
    $karateData = $captured['Short List — Karate'];
    expect(collect($judo['athletes'])->pluck('name')->all())->toBe(['Ali Hasan'])->and($judo['officials'])->toBe([])
        ->and($judo['summary'])->toBe(['male' => 1, 'female' => 0, 'officials' => 0])
        ->and($judo['overLimits'])->toBe(['Judo — Male: 1 of max 0'])
        ->and(collect($karateData['athletes'])->map(fn ($r) => [$r['name'], $r['events']])->all())->toBe([['Omar Saleh', 'Kata, Kumite']])
        ->and(collect($karateData['officials'])->pluck('name')->all())->toBe(['Coach Karim'])
        ->and($karateData['summary'])->toBe(['male' => 1, 'female' => 0, 'officials' => 1])
        ->and($karateData['overLimits'])->toBe(['Karate — Team officials: 1 of max 0']);
});
