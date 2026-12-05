<?php

use App\Enums\EventGender;
use App\Enums\PhaseStatus;
use App\Enums\SubmissionStatus;
use App\Filament\Portal\Pages\Phase3Entry;
use App\Jobs\GenerateLongListPdf;
use App\Models\Association;
use App\Models\ClothingItem;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Game;
use App\Models\GameEvent;
use App\Models\GameSport;
use App\Models\Person;
use App\Models\Sport;
use App\Models\Submission;
use App\Models\User;
use App\Services\Phases\SubmissionWorkflow;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Storage::fake(config('filesystems.private'));
    $this->assoc = Association::factory()->create(['code' => 'BJF', 'name' => 'Bahrain Judo Federation']);
    $this->game = Game::factory()->create(['name' => 'Asian Indoor Games']);
    $this->shirt = ClothingItem::factory()->create(['name' => 'T-Shirt']);
    $this->game->clothingItems()->attach($this->shirt);
    $this->judo = GameSport::factory()->create(['game_id' => $this->game->id,
        'sport_id' => Sport::factory()->create(['association_id' => $this->assoc->id, 'name' => 'Judo'])->id]);
    $this->m60 = GameEvent::factory()->create(['game_id' => $this->game->id, 'game_sport_id' => $this->judo->id,
        'event_id' => Event::factory()->create(['sport_id' => $this->judo->sport_id, 'name' => 'Men -60kg', 'gender' => EventGender::Men])->id]);
    $this->ali = Person::factory()->create(['association_id' => $this->assoc->id, 'first_name' => 'Ali', 'last_name' => 'Hasan', 'passport_scan_path' => 'scans/p.pdf']);
    $this->ali->syncSizes([$this->shirt->id => 'L']);
    $this->coach = Person::factory()->official()->create(['association_id' => $this->assoc->id, 'first_name' => 'Coach', 'last_name' => 'Karim', 'email' => 'coach@example.com']);
    $this->sub = Submission::for($this->game, $this->assoc, 3);
    $this->sub->update(['status' => SubmissionStatus::Submitted, 'reference_no' => 'BJF-G001-P3-R1', 'revision' => 1]);
    Entry::create(['submission_id' => $this->sub->id, 'person_id' => $this->ali->id, 'game_event_id' => $this->m60->id, 'game_sport_id' => $this->judo->id]);
    Entry::create(['submission_id' => $this->sub->id, 'person_id' => $this->coach->id, 'game_event_id' => null, 'game_sport_id' => $this->judo->id]);
});

it('stores the Long List PDF of each sport under the reference number', function () {
    (new GenerateLongListPdf($this->sub))->handle();

    $path = $this->sub->fresh()->pdf_paths[$this->judo->id];
    expect($path)->toBe("submissions/BJF-G001-P3-R1/{$this->judo->id}-judo-long-list.pdf")
        ->and(substr(Storage::disk(config('filesystems.private'))->get($path), 0, 4))->toBe('%PDF');
});

it('passes athlete and official rows with the spec columns to the view', function () {
    $captured = null;
    view()->composer('pdf.long-list', function ($v) use (&$captured) {
        $captured = $v->getData();
    });

    (new GenerateLongListPdf($this->sub))->handle();

    expect($captured['athleteItems'])->toBe(['T-Shirt'])
        ->and(Arr::except($captured['athletes'][0], 'photo'))->toBe([
            'name' => 'Ali Hasan', 'sport' => 'Judo', 'events' => 'Men -60kg', 'sizes' => ['L'],
        ])
        ->and(Arr::except($captured['officials'][0], 'photo'))->toBe([
            'name' => 'Coach Karim', 'function' => 'Head Coach', 'phone' => '+973 33000000',
            'sizes' => [''],
        ]);
});

it('renders the header, columns, declaration, boxes and reference', function () {
    $html = view('pdf.long-list', [
        'game' => $this->game, 'association' => $this->assoc, 'athleteItems' => ['T-Shirt'],
        'athletes' => [['photo' => null, 'name' => 'Ali Hasan', 'sport' => 'Judo', 'events' => 'Men -60kg', 'sizes' => ['L']]],
        'officials' => [['photo' => null, 'name' => 'Coach Karim', 'function' => 'Head Coach', 'phone' => '+973 33000000',
            'sizes' => ['M']]], 'officialItems' => ['T-Shirt'],
        'referenceNo' => 'BJF-G001-P3-R1', 'declaration' => 'I confirm.', 'nocLogo' => 'data:image/png;base64,AA==', 'gameLogo' => null,
        'summary' => ['male' => 1, 'female' => 0, 'officials' => 1],
    ])->render();

    expect($html)->toContain('Long List')->toContain('Bahrain Judo Federation')->toContain('Asian Indoor Games')
        ->toContain('Photo')->not->toContain('Date of birth')->not->toContain('Passport scan')->toContain('T-Shirt')->toContain('Function')
        ->toContain('Phone')->not->toContain('Email')->not->toContain('coach@example.com')->toContain('Ali Hasan')->toContain('Men -60kg')->toContain('<td class="c">M</td>')
        ->toContain('I confirm.')->toContain('Signature')->toContain('Stamp')->toContain('BJF-G001-P3-R1')
        ->toContain('Athletes Male <strong>1</strong>')->toContain('Athletes Female <strong>0</strong>')->toContain('Team officials <strong>1</strong>')
        ->and(substr_count($html, '<th class="c">T-Shirt</th>'))->toBe(2);
});

it('passes a summary of athletes by gender and team officials', function () {
    $captured = null;
    view()->composer('pdf.long-list', function ($v) use (&$captured) {
        $captured = $v->getData();
    });

    (new GenerateLongListPdf($this->sub))->handle();

    expect($captured['summary'])->toBe(['male' => 1, 'female' => 0, 'officials' => 1]);
});

it('numbers the athlete and team official rows from 1 in each table', function () {
    $athlete = fn ($name) => ['photo' => null, 'name' => $name, 'sport' => 'Judo', 'events' => 'Men -60kg', 'sizes' => []];
    $html = view('pdf.long-list', [
        'game' => $this->game, 'association' => $this->assoc, 'athleteItems' => [],
        'athletes' => [$athlete('Ali Hasan'), $athlete('Omar Saleh')],
        'officials' => [['photo' => null, 'name' => 'Coach Karim', 'function' => 'Head Coach', 'phone' => '', 'sizes' => []]],
        'referenceNo' => 'R', 'declaration' => '', 'nocLogo' => null, 'gameLogo' => null, 'summary' => ['male' => 2, 'female' => 0, 'officials' => 1],
    ])->render();
    // S.No cell, then the (empty) photo cell, then the name.
    $numbers = fn (string $part) => preg_match_all('#<td class="c">(\d+)</td>\s*<td class="c"></td>\s*<td>([^<]+)</td>#', $part, $m) ? array_combine($m[2], $m[1]) : [];
    [$athletes, $officials] = explode('<h3>Team officials</h3>', $html);

    expect(substr_count($html, '<th style="width:30px">S.No</th>'))->toBe(2)
        ->and($numbers($athletes))->toBe(['Ali Hasan' => '1', 'Omar Saleh' => '2'])
        ->and($numbers($officials))->toBe(['Coach Karim' => '1']);
});

it('is dispatched when a long list is finalised', function () {
    Bus::fake([GenerateLongListPdf::class]);
    Notification::fake();
    $this->game->associations()->attach($this->assoc);
    $this->game->phase(3)->update(['enabled' => true, 'status' => PhaseStatus::Open, 'deadline' => now()->addWeek()]);
    Entry::query()->delete();
    $this->sub->update(['status' => SubmissionStatus::Draft]);

    app(SubmissionWorkflow::class)->submit($this->sub->fresh(), User::factory()->assocAdmin($this->assoc)->create());

    Bus::assertDispatched(GenerateLongListPdf::class);
});

it('offers the download on the phase 3 page once submitted', function () {
    $this->game->associations()->attach($this->assoc);
    $this->game->phase(3)->update(['enabled' => true, 'status' => PhaseStatus::Open, 'deadline' => now()->addWeek()]);
    $this->sub->update(['pdf_paths' => ['long_list' => 'submissions/BJF-G001-P3-R1/long-list.pdf']]);
    actingInPortal(User::factory()->assocAdmin($this->assoc)->create());

    livewire(Phase3Entry::class, ['game' => $this->game->id])->assertSee('View Long List PDF');
});

it('leaves out people of another association and entries in sports hidden by a Phase 1 no', function () {
    $other = Person::factory()->create(['association_id' => Association::factory()->create()->id, 'first_name' => 'Zed', 'last_name' => 'Stranger']);
    Entry::create(['submission_id' => $this->sub->id, 'person_id' => $other->id, 'game_event_id' => $this->m60->id, 'game_sport_id' => $this->judo->id]);

    $this->game->associations()->attach($this->assoc);
    $this->game->phase(1)->update(['enabled' => true]);
    $karate = GameSport::factory()->create(['game_id' => $this->game->id,
        'sport_id' => Sport::factory()->create(['association_id' => $this->assoc->id, 'name' => 'Karate'])->id]);
    $kumite = GameEvent::factory()->create(['game_id' => $this->game->id, 'game_sport_id' => $karate->id,
        'event_id' => Event::factory()->create(['sport_id' => $karate->sport_id, 'name' => 'Kumite', 'gender' => EventGender::Men])->id]);
    $hidden = Person::factory()->create(['association_id' => $this->assoc->id, 'first_name' => 'Hidden', 'last_name' => 'Karateka']);
    Entry::create(['submission_id' => $this->sub->id, 'person_id' => $hidden->id, 'game_event_id' => $kumite->id, 'game_sport_id' => $karate->id]);
    Submission::for($this->game, $this->assoc, 1)->answers()->create(['game_sport_id' => $karate->id, 'answer' => 'no']);

    $captured = null;
    view()->composer('pdf.long-list', function ($v) use (&$captured) {
        $captured = $v->getData();
    });
    (new GenerateLongListPdf($this->sub))->handle();

    expect(collect($captured['athletes'])->pluck('name')->all())->toBe(['Ali Hasan'])
        ->and(json_encode($captured['athletes']).json_encode($captured['officials']))->not->toContain('Zed')->not->toContain('Hidden')->not->toContain('Kumite');
});

it('gives a two-sport association one Long List PDF per sport, each with only its athletes and team officials', function () {
    $karate = GameSport::factory()->create(['game_id' => $this->game->id,
        'sport_id' => Sport::factory()->create(['association_id' => $this->assoc->id, 'name' => 'Karate'])->id]);
    $kumite = GameEvent::factory()->create(['game_id' => $this->game->id, 'game_sport_id' => $karate->id,
        'event_id' => Event::factory()->create(['sport_id' => $karate->sport_id, 'name' => 'Kumite', 'gender' => EventGender::Men])->id]);
    $omar = Person::factory()->create(['association_id' => $this->assoc->id, 'first_name' => 'Omar', 'last_name' => 'Saleh']);
    $sensei = Person::factory()->official()->create(['association_id' => $this->assoc->id, 'first_name' => 'Sensei', 'last_name' => 'Taro']);
    Entry::create(['submission_id' => $this->sub->id, 'person_id' => $omar->id, 'game_event_id' => $kumite->id, 'game_sport_id' => $karate->id]);
    Entry::create(['submission_id' => $this->sub->id, 'person_id' => $sensei->id, 'game_event_id' => null, 'game_sport_id' => $karate->id]);
    $captured = [];
    view()->composer('pdf.long-list', function ($v) use (&$captured) {
        $captured[$v->getData()['title']] = $v->getData();
    });

    (new GenerateLongListPdf($this->sub))->handle();

    $paths = $this->sub->fresh()->pdf_paths;
    expect($paths)->toBe([
        $this->judo->id => "submissions/BJF-G001-P3-R1/{$this->judo->id}-judo-long-list.pdf",
        $karate->id => "submissions/BJF-G001-P3-R1/{$karate->id}-karate-long-list.pdf",
    ])
        ->and(substr(Storage::disk(config('filesystems.private'))->get($paths[$karate->id]), 0, 4))->toBe('%PDF')
        ->and(array_keys($captured))->toBe(['Long List — Judo', 'Long List — Karate'])
        ->and(collect($captured['Long List — Judo']['athletes'])->pluck('name')->all())->toBe(['Ali Hasan'])
        ->and(collect($captured['Long List — Judo']['officials'])->pluck('name')->all())->toBe(['Coach Karim'])
        ->and(collect($captured['Long List — Karate']['athletes'])->map(fn ($r) => [$r['name'], $r['sport'], $r['events']])->all())->toBe([['Omar Saleh', 'Karate', 'Kumite']])
        ->and(collect($captured['Long List — Karate']['officials'])->pluck('name')->all())->toBe(['Sensei Taro'])
        ->and($captured['Long List — Karate']['summary'])->toBe(['male' => 1, 'female' => 0, 'officials' => 1]);
});
