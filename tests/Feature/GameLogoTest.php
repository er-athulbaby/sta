<?php

use App\Enums\PhaseStatus;
use App\Filament\Portal\Pages\Games;
use App\Filament\Portal\Pages\Phase2Entry;
use App\Filament\Resources\Games\Pages\CreateGame;
use App\Filament\Resources\Games\Pages\EditGame;
use App\Jobs\GenerateEntryByEventPdfs;
use App\Models\Association;
use App\Models\Game;
use App\Models\Submission;
use App\Models\User;
use App\Support\PdfContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Storage::fake(config('filesystems.private'));
    Storage::fake(config('filesystems.default'));
    Notification::fake();
    Bus::fake();
});

function storedGameLogo(): string
{
    Storage::disk(config('filesystems.private'))->put('game-logos/logo.png', UploadedFile::fake()->image('logo.png', 20, 20)->getContent());

    return 'game-logos/logo.png';
}

it('previews the chosen logo in game setup as an image, then saves it on the private disk', function () {
    actingInAdmin(User::factory()->superAdmin()->create());
    $game = Game::factory()->create();

    $page = livewire(EditGame::class, ['record' => $game->id])->set('logo', UploadedFile::fake()->image('logo.png'))
        ->assertSeeHtml('<img src="data:image/png;base64,');

    $page->call('save')->assertHasNoErrors();
    $path = $game->fresh()->logo_path;
    expect($path)->toStartWith('game-logos/')->and($page->get('logo'))->toBeNull();
    Storage::disk(config('filesystems.private'))->assertExists($path);
    $page->assertSeeHtml('alt="Game logo"')->assertDontSeeHtml('aria-label="Logo placeholder"');
});

it('drops a chosen file that is not a JPG/PNG image instead of breaking the setup page', function () {
    actingInAdmin(User::factory()->superAdmin()->create());
    $game = Game::factory()->create();

    livewire(EditGame::class, ['record' => $game->id])->set('logo', UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf'))
        ->assertHasErrors('logo')->assertSet('logo', null)->assertSeeHtml('aria-label="Logo placeholder"');
});

it('stores the logo chosen when creating a game', function () {
    actingInAdmin(User::factory()->superAdmin()->create());

    livewire(CreateGame::class)->fillForm([
        'name' => 'GCC Youth Games 2027', 'start_date' => '2027-04-01', 'end_date' => '2027-04-10',
        'reminder_days' => ['7'], 'logo_path' => UploadedFile::fake()->image('logo.png'),
    ])->call('create')->assertHasNoFormErrors();

    Storage::disk(config('filesystems.private'))->assertExists(Game::sole()->logo_path);
});

it('puts the game logo in the PDF context as an image data URI', function () {
    $game = Game::factory()->create(['logo_path' => storedGameLogo()]);
    $s = Submission::for($game, Association::factory()->create(), 1);

    expect(PdfContext::for($s->fresh())['gameLogo'])->toStartWith('data:image/png;base64,')
        ->and(GenerateEntryByEventPdfs::dataUri('game-logos/missing.png'))->toBeNull();
});

it('shows the game logo on the portal game card and phase header only when the game has one', function () {
    $assoc = Association::factory()->create();
    $game = Game::factory()->create(['published_at' => now(), 'logo_path' => storedGameLogo()]);
    $game->associations()->attach($assoc);
    $game->phase(2)->update(['enabled' => true, 'status' => PhaseStatus::Open, 'deadline' => now()->addWeek()]);
    actingInPortal(User::factory()->assocAdmin($assoc)->create());

    livewire(Games::class)->assertSeeHtml('alt="'.e($game->name).' logo"');
    livewire(Phase2Entry::class, ['game' => $game->id])->assertSeeHtml('alt="'.e($game->name).' logo"');

    $game->update(['logo_path' => null]);
    livewire(Games::class)->assertSee($game->name)->assertDontSeeHtml('alt="'.e($game->name).' logo"');
    livewire(Phase2Entry::class, ['game' => $game->id])->assertDontSeeHtml('alt="'.e($game->name).' logo"');
});
