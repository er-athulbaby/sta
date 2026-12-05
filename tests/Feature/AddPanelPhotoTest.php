<?php

use App\Enums\EventGender;
use App\Enums\PhaseStatus;
use App\Filament\Portal\Pages\Phase3Entry;
use App\Filament\Resources\Games\Pages\StaPhase3Edit;
use App\Models\Association;
use App\Models\Event;
use App\Models\Game;
use App\Models\GameEvent;
use App\Models\GameSport;
use App\Models\Person;
use App\Models\Sport;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    Bus::fake();
    Storage::fake(config('filesystems.private'), ['serve' => true]);
    $this->assoc = Association::factory()->create();
    $this->game = Game::factory()->create();
    $this->game->associations()->attach($this->assoc);
    $this->game->phase(3)->update(['enabled' => true, 'status' => PhaseStatus::Open, 'deadline' => now()->addWeek()]);
    $judo = GameSport::factory()->create(['game_id' => $this->game->id,
        'sport_id' => Sport::factory()->create(['association_id' => $this->assoc->id, 'name' => 'Judo'])->id]);
    $this->m60 = GameEvent::factory()->create(['game_id' => $this->game->id, 'game_sport_id' => $judo->id,
        'event_id' => Event::factory()->create(['sport_id' => $judo->sport_id, 'name' => 'Men -60kg', 'gender' => EventGender::Men])->id]);
    Storage::disk(config('filesystems.private'))->put('photos/ali.jpg', 'x');
    $this->ali = Person::factory()->complete()->create(['association_id' => $this->assoc->id, 'first_name' => 'Ali', 'last_name' => 'Hasan', 'photo_path' => 'photos/ali.jpg']);
    $this->omar = Person::factory()->complete()->create(['association_id' => $this->assoc->id, 'first_name' => 'Omar', 'last_name' => 'Saleh', 'photo_path' => null]);
    actingInPortal(User::factory()->assocAdmin($this->assoc)->create());
});

it('shows the photo or the initials in the picker rows and the pop-up header', function () {
    $ali = $this->ali->fresh();
    livewire(Phase3Entry::class, ['game' => $this->game->id])->call('openPanel', 'athlete')
        ->assertSeeHtml('alt="Photo of Ali Hasan"')->assertSeeHtml(basename($ali->photo_path))
        ->assertDontSeeHtml('alt="Photo of Omar Saleh"')->assertSeeHtml('role="img" aria-label="Omar Saleh">OS</span>')
        ->call('openAdd', $ali->id, $this->m60->id)
        ->assertSeeHtml('style="object-fit: cover" class="sta-avatar sta-avatar-lg"');
});

it('previews a quick-form photo and shows it in the picker once saved', function () {
    $page = livewire(Phase3Entry::class, ['game' => $this->game->id])->call('openPanel', 'athlete')
        ->set('newPersonPhoto', UploadedFile::fake()->image('me.jpg'))
        ->assertSeeHtml('alt="Photo of me.jpg"')
        ->set('newPerson', ['first_name' => 'Hamad', 'last_name' => 'Isa', 'dob' => '2004-05-01', 'gender' => 'male',
            'nationality' => 'Bahrain', 'passport_no' => 'BH1112223', 'passport_expiry' => now()->addYears(2)->toDateString(), 'cross_checked' => true])
        ->call('createPerson', false)->assertHasNoErrors();

    expect(Person::where('first_name', 'Hamad')->value('photo_path'))->not->toBeNull();
    $page->call('openPanel', 'athlete')->assertSeeHtml('alt="Photo of Hamad Isa"');
});

it('shows the photos on the STA Edit as STA page too', function () {
    $s = Submission::for($this->game, $this->assoc, 3);
    actingInAdmin(User::factory()->superAdmin()->create());

    livewire(StaPhase3Edit::class, ['record' => $this->game->getRouteKey(), 'submission' => $s])
        ->call('openPanel', 'athlete')->assertSeeHtml('alt="Photo of Ali Hasan"')
        ->call('openAdd', $this->ali->id, $this->m60->id)->assertSeeHtml('style="object-fit: cover" class="sta-avatar sta-avatar-lg"');
});
