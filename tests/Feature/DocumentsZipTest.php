<?php

use App\Enums\PersonGender;
use App\Enums\PersonType;
use App\Enums\StaPermission;
use App\Enums\SubmissionStatus;
use App\Filament\Resources\Games\Pages\GameDashboard;
use App\Jobs\BuildDocumentsZip;
use App\Models\Association;
use App\Models\Game;
use App\Models\GameEvent;
use App\Models\GameSport;
use App\Models\Person;
use App\Models\Sport;
use App\Models\Submission;
use App\Models\User;
use App\Services\Reports\GameReports;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->disk = Storage::fake(config('filesystems.private'));
    $this->disk->buildTemporaryUrlsUsing(fn (string $path) => 'https://files.test/'.$path);

    $this->game = Game::factory()->create(['name' => 'GCC Games']);
    $this->assoc = Association::factory()->create(['name' => 'Bahrain Volleyball / Beach Association']);
    $this->other = Association::factory()->create(['name' => 'Qatar Judo Federation']); // invited, nothing submitted
    $this->game->associations()->attach([$this->assoc->id, $this->other->id]);
    $sport = fn (string $name) => GameSport::factory()->create(['game_id' => $this->game->id,
        'sport_id' => Sport::factory()->create(['association_id' => $this->assoc->id, 'name' => $name])->id]);
    $this->volley = $sport('Volleyball');
    $this->beach = $sport('Beach Volleyball');
    $event = fn (GameSport $gs) => GameEvent::factory()->create(['game_id' => $this->game->id, 'game_sport_id' => $gs->id]);
    [$this->team, $this->indoor2, $this->beachPairs] = [$event($this->volley), $event($this->volley), $event($this->beach)];

    $person = fn (array $a) => Person::factory()->create(['association_id' => $this->assoc->id, ...$a]);
    $this->ahmed = $person(['first_name' => 'Ahmed', 'last_name' => 'Saleh', 'full_name' => 'Ahmed Sadeq M Saleh', 'gender' => PersonGender::Male,
        'photo_path' => 'photos/ahmed.jpg', 'passport_scan_path' => 'scans/ahmed.pdf', 'wada_certificate_path' => 'scans/ahmed-wada.pdf']);
    $this->sara = $person(['first_name' => 'Sara', 'last_name' => 'Ali', 'full_name' => 'Sara Ali', 'gender' => PersonGender::Female,
        'photo_path' => 'photos/sara.PNG']);
    $this->twin = $person(['first_name' => 'Sara', 'last_name' => 'Ali', 'full_name' => 'sara ali', 'gender' => PersonGender::Female,
        'photo_path' => 'photos/twin.jpg']);
    $this->coach = $person(['first_name' => 'Anis', 'last_name' => 'Chaieb', 'full_name' => 'Anis Chaieb', 'type' => PersonType::Official,
        'function' => 'Coach', 'gender' => null, 'photo_path' => 'photos/anis.jpg', 'passport_scan_path' => 'scans/anis.pdf']);
    foreach (['photos/ahmed.jpg' => 'ahmed-photo', 'scans/ahmed.pdf' => 'ahmed-passport', 'scans/ahmed-wada.pdf' => 'ahmed-wada',
        'photos/sara.PNG' => 'sara-photo', 'photos/twin.jpg' => 'twin-photo', 'photos/anis.jpg' => 'anis-photo', 'scans/anis.pdf' => 'anis-passport'] as $path => $body) {
        $this->disk->put($path, $body);
    }

    $s = Submission::for($this->game, $this->assoc, 3);
    // Ahmed: two events of Volleyball (one folder there) and Beach Volleyball (a second sport folder).
    foreach ([[$this->ahmed, $this->team], [$this->ahmed, $this->indoor2], [$this->ahmed, $this->beachPairs],
        [$this->sara, $this->team], [$this->twin, $this->team]] as [$p, $ge]) {
        $s->entries()->create(['person_id' => $p->id, 'game_event_id' => $ge->id, 'game_sport_id' => $ge->game_sport_id]);
    }
    $s->entries()->create(['person_id' => $this->coach->id, 'game_event_id' => null, 'game_sport_id' => $this->volley->id]);
    $s->update(['status' => SubmissionStatus::Submitted]);

    $this->user = grantSta(User::factory()->sta()->create(), StaPermission::ExportGameFiles, StaPermission::ViewMedical);
});

/** @return array<string, string> entry name => contents (folders end with "/") */
function docsZip(): array
{
    $paths = Storage::disk(config('filesystems.private'))->allFiles('exports');
    expect($paths)->toHaveCount(1);
    $tmp = tempnam(sys_get_temp_dir(), 'dz');
    file_put_contents($tmp, Storage::disk(config('filesystems.private'))->get($paths[0]));
    $zip = new ZipArchive;
    $zip->open($tmp);
    $out = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($tmp);
    ksort($out);

    return $out;
}

it('builds Association / Sport / Athletes|Team officials / Male|Female / name folders with photo, passport and medical certificate', function () {
    (new BuildDocumentsZip($this->game, $this->user, 3))->handle(app(GameReports::class));

    $a = 'Bahrain Volleyball _ Beach Association';
    expect(Storage::disk(config('filesystems.private'))->allFiles('exports')[0])->toEndWith('/gcc-games-long-list-documents.zip')
        ->and(docsZip())->toBe([
            "$a/Beach Volleyball/Athletes/Male/Ahmed Sadeq M Saleh/medical-certificate.pdf" => 'ahmed-wada',
            "$a/Beach Volleyball/Athletes/Male/Ahmed Sadeq M Saleh/passport.pdf" => 'ahmed-passport',
            "$a/Beach Volleyball/Athletes/Male/Ahmed Sadeq M Saleh/photo.jpg" => 'ahmed-photo',
            "$a/Volleyball/Athletes/Female/Sara Ali/photo.png" => 'sara-photo',
            "$a/Volleyball/Athletes/Female/sara ali (2)/photo.jpg" => 'twin-photo',
            "$a/Volleyball/Athletes/Male/Ahmed Sadeq M Saleh/medical-certificate.pdf" => 'ahmed-wada',
            "$a/Volleyball/Athletes/Male/Ahmed Sadeq M Saleh/passport.pdf" => 'ahmed-passport',
            "$a/Volleyball/Athletes/Male/Ahmed Sadeq M Saleh/photo.jpg" => 'ahmed-photo',
            "$a/Volleyball/Team officials/Gender not set/Anis Chaieb/passport.pdf" => 'anis-passport',
            "$a/Volleyball/Team officials/Gender not set/Anis Chaieb/photo.jpg" => 'anis-photo',
            'missing-files.txt' => "Qatar Judo Federation: no submitted Long List.\n"
                ."Bahrain Volleyball / Beach Association / Volleyball / Sara Ali: passport\n"
                ."Bahrain Volleyball / Beach Association / Volleyball / Sara Ali: medical-certificate\n"
                ."Bahrain Volleyball / Beach Association / Volleyball / sara ali: passport\n"
                ."Bahrain Volleyball / Beach Association / Volleyball / sara ali: medical-certificate\n"
                ."Bahrain Volleyball / Beach Association / Volleyball / Anis Chaieb: medical-certificate\n",
        ]);
    expect(Activity::where('event', 'exported')->where('description', 'documents ZIP exported')->exists())->toBeTrue()
        ->and($this->user->notifications()->sole()->data['title'])->toBe('Documents ZIP ready');
});

it('leaves medical certificates out for users without medical access', function () {
    $user = grantSta(User::factory()->sta()->create(), StaPermission::ExportGameFiles);
    (new BuildDocumentsZip($this->game, $user, 3, $this->assoc->id))->handle(app(GameReports::class));

    $zip = docsZip();
    expect(collect(array_keys($zip))->filter(fn ($n) => str_contains($n, 'medical-certificate')))->toBeEmpty()
        ->and($zip['missing-files.txt'])->toStartWith('Medical certificates left out: they need "View medical & health data".')
        ->and($zip['missing-files.txt'])->not->toContain('Qatar Judo Federation'); // filtered to one association
});

it('reads the Short List from Phase 4', function () {
    $s4 = Submission::for($this->game, $this->assoc, 4);
    $s4->entries()->create(['person_id' => $this->sara->id, 'game_event_id' => $this->team->id, 'game_sport_id' => $this->volley->id]);
    $s4->update(['status' => SubmissionStatus::Submitted]);
    (new BuildDocumentsZip($this->game, $this->user, 4, $this->assoc->id))->handle(app(GameReports::class));

    expect(Storage::disk(config('filesystems.private'))->allFiles('exports')[0])->toEndWith('/gcc-games-short-list-documents.zip')
        ->and(array_keys(docsZip()))->toBe(['Bahrain Volleyball _ Beach Association/Volleyball/Athletes/Female/Sara Ali/photo.png', 'missing-files.txt']);
});

it('refuses at run time without the game system files permission', function () {
    $user = User::factory()->sta()->create();
    (new BuildDocumentsZip($this->game, $user, 3))->handle(app(GameReports::class));

    expect(Storage::disk(config('filesystems.private'))->allFiles('exports'))->toBe([])
        ->and($user->notifications()->sole()->data['title'])->toBe('Documents ZIP not built');
});

it('offers the button on the game dashboard and queues the ZIP', function () {
    Bus::fake();
    $this->actingAs(grantSta($this->user, StaPermission::ViewSubmissions));

    livewire(GameDashboard::class, ['record' => $this->game->getRouteKey()])->assertSee('Download documents ZIP')
        ->callAction('documentsZip', ['phase' => 3, 'association_id' => $this->assoc->id])->assertNotified('Building the documents ZIP');

    Bus::assertDispatched(BuildDocumentsZip::class, fn ($job) => $job->phase === 3 && $job->associationId === $this->assoc->id && $job->user->is($this->user));
});

it('hides the button from STA users without the permission', function () {
    $this->actingAs(grantSta(User::factory()->sta()->create(), StaPermission::ManageGames, StaPermission::ViewSubmissions));

    livewire(GameDashboard::class, ['record' => $this->game->getRouteKey()])->assertDontSee('Download documents ZIP');
});
