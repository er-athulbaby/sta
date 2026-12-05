<?php

namespace App\Jobs;

use App\Models\Setting;
use App\Models\Submission;
use App\Support\PdfContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class GenerateEntryByEventPdfs implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $backoff = 60;

    public function __construct(public Submission $submission) {}

    public function handle(): void
    {
        $s = $this->submission->fresh(['game', 'association']);
        $disk = Storage::disk(config('filesystems.private'));
        $paths = [];
        $counts = $s->numbers()->pluck('count', 'game_event_id');
        $sportTotals = $s->sportTotals()->get()->keyBy('game_sport_id');
        $context = PdfContext::for($s);
        foreach ($s->game->phase2SportsFor($s->association) as $gs) {
            $order = ['men' => 0, 'women' => 1, 'mixed' => 2];
            $rows = $gs->gameEvents->map(fn ($ge) => [
                'event' => $ge->event->name, 'gender' => $ge->event->gender->value, 'count' => (int) ($counts[$ge->id] ?? 0), 'max' => $ge->p2_max_athletes,
            ])->sortBy([fn ($a, $b) => ($order[$a['gender']] ?? 3) <=> ($order[$b['gender']] ?? 3), ['event', 'asc']])->values()->all();
            $totals = ['men' => collect($rows)->where('gender', 'men')->sum('count'), 'women' => collect($rows)->where('gender', 'women')->sum('count'),
                'total' => collect($rows)->sum('count')];
            $t = $sportTotals->get($gs->id);
            $html = view('pdf.entry-by-event', [
                'game' => $s->game, 'association' => $s->association, 'gameSport' => $gs, 'sportName' => $gs->sport->name,
                'rows' => $rows, 'totals' => $totals, 'referenceNo' => $s->reference_no,
                'participants' => ['male' => $t?->male, 'female' => $t?->female],
                'medals' => ['gold' => $t?->gold, 'silver' => $t?->silver, 'bronze' => $t?->bronze],
                'achievement' => $t?->expected_achievement,
                'declaration' => Setting::declaration($s->phase),
                ...$context,
            ])->render();
            $path = 'submissions/'.$s->reference_no.'/'.$gs->id.'-'.Str::slug($gs->sport->name).'.pdf';
            $disk->put($path, PdfContext::pdf($html));
            $paths[$gs->id] = $path;
        }
        $s->forceFill(['pdf_paths' => $paths])->saveQuietly();
    }

    public static function dataUri(?string $path): ?string
    {
        $disk = Storage::disk(config('filesystems.private'));
        if (! $path || ! $disk->exists($path)) {
            return null;
        }

        // The type comes from the bytes: a disk's stored content type (S3) can be missing or generic, and dompdf only draws images.
        $bytes = $disk->get($path);
        $mime = finfo_buffer(finfo_open(FILEINFO_MIME_TYPE), $bytes);

        return str_starts_with((string) $mime, 'image/') ? 'data:'.$mime.';base64,'.base64_encode($bytes) : null;
    }
}
