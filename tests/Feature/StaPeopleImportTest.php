<?php

use App\Exports\PeopleTemplateExport;
use App\Filament\Pages\ImportPeople;
use App\Models\Association;
use App\Models\Person;
use App\Models\User;
use Illuminate\Http\UploadedFile;

use function Pest\Livewire\livewire;

function staImportFile(): UploadedFile
{
    $dir = storage_path('app/testing');
    is_dir($dir) || mkdir($dir, 0777, true);
    $path = $dir.'/sta-import-'.uniqid().'.xlsx';
    (new PeopleTemplateExport)->writeTo($path); // the two example rows

    return UploadedFile::fake()->createWithContent('people.xlsx', file_get_contents($path));
}

it('lets STA import people into the chosen association from People', function () {
    $this->actingAs(User::factory()->superAdmin()->create());
    $assoc = Association::factory()->create();

    $this->get('/admin/people')->assertSee('Import Excel');
    $this->get('/admin/people/import')->assertOk()->assertSee('Download template');

    livewire(ImportPeople::class)
        ->set('data.association_id', $assoc->id)->set('data.file', staImportFile())
        ->call('import')->assertHasNoErrors()->assertNotified('2 people imported into '.$assoc->name);

    expect(Person::where('association_id', $assoc->id)->count())->toBe(2);
});

it('needs an association before importing', function () {
    $this->actingAs(User::factory()->superAdmin()->create());

    livewire(ImportPeople::class)->set('data.file', staImportFile())->call('import')->assertHasErrors(['data.association_id']);
    expect(Person::count())->toBe(0);
});

it('hides the admin import from STA users without People New', function () {
    $this->actingAs(User::factory()->sta()->create()); // no group permissions
    $this->get('/admin/people/import')->assertForbidden();
});
