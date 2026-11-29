<?php

namespace App\Filament\Pages;

use App\Enums\StaAction;
use App\Enums\StaArea;
use App\Exports\PeopleTemplateExport;
use App\Filament\Resources\People\PersonResource;
use App\Models\Association;
use App\Services\PeopleImporter;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** STA's Excel import into a chosen association's registry (same template and checks as the portal's ImportPeople). Opened from People. */
class ImportPeople extends Page
{
    protected static ?string $title = 'Import people from Excel';

    protected static ?string $slug = 'people/import';

    protected static bool $shouldRegisterNavigation = false;

    public ?array $data = [];

    /** @var array<int, array<int, string>> */
    public array $rowErrors = [];

    /** Adding people needs People › New, checked on every request. */
    public static function canAccess(array $parameters = []): bool
    {
        return StaArea::People->can(StaAction::New);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function getBreadcrumbs(): array
    {
        return [PersonResource::getUrl() => 'People', 'Excel import'];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('association_id')->label('Association')->required()->searchable()
                ->options(fn () => Association::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')),
            // storeFiles(false): state keeps the TemporaryUploadedFile, so no client-supplied path is ever trusted.
            FileUpload::make('file')->label('Excel file (.xlsx)')->required()->storeFiles(false)
                ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->maxSize(5120),
        ])->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make('Choose the association, download the template, fill one row per athlete or team official (replace the two example rows), then upload it. Every row is checked first; nothing is saved unless all rows are valid. Photos, scans and clothing sizes are added afterwards on each person.'),
            Form::make([EmbeddedSchema::make('form')])->id('form'),
            View::make('filament.portal.pages.import-errors'),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('template')->label('Download template')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->action(fn () => (new PeopleTemplateExport(user: auth()->user()))->download()),
            Action::make('import')->label('Validate and import')->action('import'),
        ];
    }

    public function import(PeopleImporter $importer): void
    {
        $state = $this->form->getState();
        $association = Association::query()->where('is_active', true)->find($state['association_id'] ?? null);
        $file = $state['file'];
        $file = is_array($file) ? array_values($file)[0] : $file;
        if (! $association) {
            throw ValidationException::withMessages(['data.association_id' => 'Choose an active association.']);
        }
        if (! $file instanceof TemporaryUploadedFile) {
            throw ValidationException::withMessages(['data.file' => 'Please upload the Excel file again.']);
        }

        try {
            $result = $importer->import($file->getRealPath(), $association, auth()->user());
        } finally {
            $file->delete();
        }
        $this->rowErrors = $result->errors;

        $result->ok()
            ? Notification::make()->success()->title("{$result->created} people imported into {$association->name}")->send()
            : Notification::make()->danger()->title('Nothing was imported. Fix the rows below and upload again.')->send();

        $this->form->fill(['association_id' => $association->id]);
    }
}
