<?php

namespace App\Jobs;

use App\Enums\PersonGender;
use App\Enums\PersonType;
use App\Models\GameSport;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Submission;
use App\Services\Phases\LongListChecks;
use App\Support\PdfContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** One Long List PDF per sport the association entered (like Entry by Event): pdf_paths is keyed by game_sport_id. */
class GenerateLongListPdf implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $backoff = 60;

    /** File name suffix and title; GenerateShortListPdf overrides them for Phase 4. */
    protected const FILE = 'long-list.pdf';

    protected const TITLE = 'Long List';

    public function __construct(public Submission $submission) {}

    public function handle(): void
    {
        $s = $this->submission->fresh(['game', 'association']);
        $disk = Storage::disk(config('filesystems.private'));
        $paths = [];
        foreach ($s->game->phase2SportsFor($s->association) as $gs) {
            $path = 'submissions/'.$s->reference_no.'/'.$gs->id.'-'.Str::slug($gs->sport->name).'-'.static::FILE;
            $disk->put($path, $this->output($gs->id));
            $paths[$gs->id] = $path;
        }
        $s->forceFill(['pdf_paths' => $paths])->saveQuietly();
    }

    /** The PDF bytes of one sport for the saved entries (also the portal "Preview PDF"); null or an unknown id: the first sport. */
    public function output(?int $gameSportId = null): string
    {
        $s = $this->submission->fresh(['game.clothingItems', 'association']);
        $sports = $s->game->phase2SportsFor($s->association)->keyBy('id');
        $gs = $sports->get((int) $gameSportId) ?? $sports->first();
        $entries = $s->entries()->get()->filter(fn ($e) => $gs && (int) $e->game_sport_id === $gs->id);
        $people = Person::withoutGlobalScopes()->with('sizes')->where('association_id', $s->association_id)
            ->whereKey($entries->pluck('person_id')->unique()->all())->get()->keyBy('id');
        $entries = $entries->filter(fn ($e) => $people->has($e->person_id));
        $items = $s->game->clothingItems->sortBy('name')->values();
        $athleteItems = $items->filter(fn ($i) => $i->applies_to->includes(PersonType::Athlete))->values();
        $officialItems = $items->filter(fn ($i) => $i->applies_to->includes(PersonType::Official))->values();

        // One row per athlete, the events joined.
        $athletes = $entries->whereNotNull('game_event_id')->groupBy('person_id')
            ->map(function ($group) use ($people, $gs, $athleteItems) {
                $p = $people[$group->first()->person_id];
                $sizes = $p->sizes->pluck('size', 'clothing_item_id');

                return [
                    'photo' => GenerateEntryByEventPdfs::dataUri($p->photo_path),
                    'name' => $p->full_name ?: $p->fullName(),
                    'sport' => $gs->sport->name,
                    'events' => $gs->gameEvents->whereIn('id', $group->pluck('game_event_id')->all())->map(fn ($ge) => $ge->event->name)->sort()->implode(', '),
                    'sizes' => $athleteItems->map(fn ($i) => $sizes->get($i->id, ''))->all(),
                ];
            })->sortBy('name')->values()->all();

        // The sport's team officials; the function chosen for this sport (registry position when none).
        $functions = LongListChecks::officialFunctions($s);
        $officials = $entries->whereNull('game_event_id')->pluck('person_id')->unique()
            ->map(function ($id) use ($people, $officialItems, $functions, $gs) {
                $p = $people[$id];
                $sizes = $p->sizes->pluck('size', 'clothing_item_id');

                return [
                    'photo' => GenerateEntryByEventPdfs::dataUri($p->photo_path),
                    'name' => $p->full_name ?: $p->fullName(),
                    'function' => LongListChecks::officialFunction($functions, $p, $gs->id),
                    'phone' => filled($p->phone) ? $p->phone_cc.' '.$p->phone : '',
                    'sizes' => $officialItems->map(fn ($i) => $sizes->get($i->id, ''))->all(),
                ];
            })->sortBy('name')->values()->all();

        $athleteIds = $entries->whereNotNull('game_event_id')->pluck('person_id')->unique();
        $summary = [
            'male' => $athleteIds->filter(fn ($id) => $people[$id]->gender === PersonGender::Male)->count(),
            'female' => $athleteIds->filter(fn ($id) => $people[$id]->gender === PersonGender::Female)->count(),
            'officials' => count($officials),
        ];

        $html = view('pdf.long-list', [
            'summary' => $summary,
            'game' => $s->game, 'association' => $s->association, 'athletes' => $athletes, 'officials' => $officials,
            'athleteItems' => $athleteItems->pluck('name')->all(), 'officialItems' => $officialItems->pluck('name')->all(), 'referenceNo' => $s->reference_no,
            'declaration' => Setting::declaration($s->phase),
            ...PdfContext::for($s),
            'title' => static::TITLE.($gs ? ' — '.$gs->sport->name : ''), 'justification' => $s->justification,
            'overLimits' => $gs ? $this->overLimits($s, $gs) : [],
        ])->render();

        return PdfContext::pdf($html, 'landscape');
    }

    /** @return list<string> the sport's limits the list exceeds, for the justification box (Short List only). */
    protected function overLimits(Submission $s, GameSport $gs): array
    {
        return [];
    }
}
