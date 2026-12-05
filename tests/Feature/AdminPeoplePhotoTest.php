<?php

use App\Enums\PersonType;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

it('shows uploaded photos of athletes and team officials in the admin People list and side card', function () {
    Storage::fake(config('filesystems.private'), ['serve' => true]);
    Storage::disk(config('filesystems.private'))->put('photos/ahmed.jpg', 'x');
    Storage::disk(config('filesystems.private'))->put('photos/coach.jpg', 'x');
    Person::factory()->create(['first_name' => 'Ahmed', 'last_name' => 'Saleh', 'photo_path' => 'photos/ahmed.jpg']);
    Person::factory()->create(['first_name' => 'Anis', 'last_name' => 'Chaieb', 'type' => PersonType::Official, 'function' => 'Coach', 'photo_path' => 'photos/coach.jpg']);
    Person::factory()->create(['first_name' => 'Omar', 'last_name' => 'Noor', 'photo_path' => null]);

    $html = $this->actingAs(User::factory()->superAdmin()->create())->get('/admin/people')->assertOk()->getContent();

    expect($html)->toContain('alt="Photo of Ahmed Saleh"')->toContain('alt="Photo of Anis Chaieb"')
        ->and(substr_count($html, 'alt="Photo of Ahmed Saleh"'))->toBe(2) // list row + side card (first row is selected)
        ->and($html)->not->toContain('alt="Photo of Omar Noor"'); // no photo: initials circle
});
