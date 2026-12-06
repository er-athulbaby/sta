<?php

namespace App\Jobs;

use App\Enums\StaAction;
use App\Enums\StaArea;
use App\Enums\SubmissionStatus;
use App\Models\Game;
use App\Models\GamePhase;
use App\Models\Person;
use App\Models\Submission;
use App\Models\User;
use App\Services\Reports\GameReports;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Documents ZIP of a game's submitted Long List (Phase 3) or Short List (Phase 4):
 * Association / Sport / Athletes|Team officials / Male|Female / Person name / photo, passport, medical-certificate.
 * One folder per person per sport; the medical certificate is the WADA/TUE upload, only for users who may view medical data.
 */
class BuildDocumentsZip implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // As BuildGameFilesZip: one long attempt (a retry while a killed run still writes would build the ZIP twice).
    public $timeout = 600;

    public $tries = 1;

    public const FILES = ['photo_path' => 'photo', 'passport_scan_path' => 'passport', 'wada_certificate_path' => 'medical-certificate'];

    public const NO_GENDER = 'Gender not set';

    /** Local working dir, fixed at dispatch so failed() can remove it (the ZIP is "{$dir}.zip"). */
    public string $dir;

    public function __construct(public Game $game, public User $user, public int $phase, public ?int $associationId = null)
    {
        $this->dir = sys_get_temp_dir().'/docs-'.Str::uuid();
    }

    public function failed(?Throwable $e): void
    {
        File::deleteDirectory($this->dir);
        File::delete("{$this->dir}.zip");
        Notification::make()->danger()->title('Documents ZIP not built')
            ->body('Something went wrong while building the ZIP. Please try again.')->sendToDatabase($this->user);
    }

    public function handle(GameReports $reports): void
    {
        $game = $this->game->fresh();
        // Re-checked at run time: the game may be back in draft, or the requester may have lost the permission, since the click.
        $refusal = match (true) {
            ! in_array($this->phase, [3, 4], true) => 'Choose the Long List or the Short List.',
            ! $game->isPublished() => "{$game->name} is a draft: draft games have no documents ZIP.",
            ! StaArea::GameSystemFiles->can(StaAction::Print, $this->user) => 'You no longer have permission to export game documents.',
            default => null,
        };
        if ($refusal) {
            Notification::make()->danger()->title('Documents ZIP not built')->body($refusal)->sendToDatabase($this->user);

            return;
        }

        $files = self::FILES;
        $missing = [];
        if (! Person::canViewMedical($this->user)) {
            unset($files['wada_certificate_path']);
            $missing[] = 'Medical certificates left out: they need "View medical & health data".';
        }
        $listName = GamePhase::NAMES[$this->phase];
        $submissions = Submission::withoutGlobalScope('association')
            ->with(['association', 'entries.person', 'entries.gameSport.sport'])
            ->where(['game_id' => $game->id, 'phase' => $this->phase, 'status' => SubmissionStatus::Submitted])
            ->when($this->associationId, fn ($q) => $q->where('association_id', $this->associationId))
            ->get()->sortBy('association.name');
        $without = $game->associations()->when($this->associationId, fn ($q) => $q->whereKey($this->associationId))
            ->whereNotIn('associations.id', $submissions->pluck('association_id'))->orderBy('name')->pluck('name');
        foreach ($without as $name) {
            $missing[] = "{$name}: no submitted {$listName}.";
        }

        $disk = Storage::disk(config('filesystems.private'));
        $dir = $this->dir;
        $tmp = "{$dir}.zip";
        File::ensureDirectoryExists($dir);
        $path = 'exports/'.Str::uuid().'/'.Str::slug($game->name).'-'.Str::slug($listName).'-documents.zip';
        $count = 0;
        $people = 0;
        try {
            $zip = new ZipArchive;
            // Every ZipArchive call is checked: a corrupt or empty ZIP must never be offered as ready.
            $ok = fn (bool $done, string $what) => $done ?: throw new RuntimeException("ZIP {$what} failed.");
            $ok($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'open');
            $folders = []; // lower-cased folder paths in use, for " (2)" on duplicate names (Windows folders ignore case)
            foreach ($submissions as $s) {
                $assoc = BuildGameFilesZip::safeSegment($s->association->name);
                // One folder per person per sport: an athlete in several events of a sport appears once in it.
                foreach ($reports->visibleEntries($game, $s)->filter(fn ($e) => $e->person && $e->gameSport)
                    ->groupBy(fn ($e) => $e->game_sport_id.'-'.($e->game_event_id ? 'a' : 'o').'-'.$e->person_id) as $group) {
                    $e = $group->first();
                    $p = $e->person;
                    $name = $p->full_name ?: $p->fullName();
                    $base = implode('/', [$assoc, BuildGameFilesZip::safeSegment($e->gameSport->sport->name),
                        $e->game_event_id ? 'Athletes' : 'Team officials', $p->gender?->label() ?? self::NO_GENDER]);
                    $folder = $base.'/'.BuildGameFilesZip::safeSegment($name);
                    for ($n = 2; isset($folders[mb_strtolower($folder)]); $n++) {
                        $folder = $base.'/'.BuildGameFilesZip::safeSegment($name)." ({$n})";
                    }
                    $folders[mb_strtolower($folder)] = true;
                    $people++;
                    $added = 0;
                    foreach ($files as $column => $label) {
                        $file = $p->{$column};
                        if (blank($file) || ! $disk->exists($file)) {
                            $missing[] = "{$s->association->name} / {$e->gameSport->sport->name} / {$name}: {$label}";

                            continue;
                        }
                        // Copied to local temp first: ZipArchive::addFile reads only on close(), and the disk may be S3.
                        $local = $dir.'/'.(++$count);
                        $in = $disk->readStream($file);
                        $out = fopen($local, 'w');
                        stream_copy_to_stream($in, $out);
                        fclose($in);
                        fclose($out);
                        $ext = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($file, PATHINFO_EXTENSION))) ?: 'bin';
                        $ok($zip->addFile($local, "{$folder}/{$label}.{$ext}"), 'addFile');
                        $added++;
                    }
                    if ($added === 0) {
                        $ok($zip->addEmptyDir($folder), 'addEmptyDir'); // the person still shows, with their files listed as missing
                    }
                }
            }
            if ($missing || $people === 0) {
                $ok($zip->addFromString('missing-files.txt', implode("\n", $missing ?: ["No submitted {$listName}."])."\n"), 'addFromString');
            }
            $ok($zip->close(), 'close');

            $stream = fopen($tmp, 'r');
            $disk->put($path, $stream);
            fclose($stream);
        } finally {
            File::deleteDirectory($dir);
            File::delete($tmp);
        }
        // ponytail: ZIPs stay under exports/ until removed, like the files ZIP; add a scheduled prune if storage grows.

        activity()->performedOn($game)->causedBy($this->user)->event('exported')
            ->withProperties(['list' => $listName, 'people' => $people, 'files' => $count, 'missing' => count($missing),
                'documents' => array_values($files), 'association_id' => $this->associationId])
            ->log('documents ZIP exported');

        Notification::make()->success()->title('Documents ZIP ready')
            ->body("{$game->name}, {$listName}: {$people} people, {$count} files. The link works for 5 minutes.")
            ->actions([Action::make('download')->label('Download ZIP')
                ->url($disk->temporaryUrl($path, now()->addMinutes(5)), shouldOpenInNewTab: true)])
            ->sendToDatabase($this->user);
    }
}
