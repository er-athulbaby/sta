<?php

namespace App\Services\Phases;

use App\Enums\PersonGender;
use App\Enums\SubmissionStatus;
use App\Models\GameSport;
use App\Models\Person;
use App\Models\Submission;
use Illuminate\Support\Facades\DB;

/** Phase 4 (Short List) rules: people come only from the submitted Long List of the sport (athletes may change events); limits warn, and then need a justification. */
final class ShortListChecks
{
    public const LONG_LIST_FIRST = 'Submit the Long List first.';

    public const NOT_ON_LONG_LIST = 'Choose only people on your submitted Long List for this sport.';

    public const JUSTIFICATION_REQUIRED = 'The Short List is over a limit: give a justification before submitting.';

    public const KINDS = ['men' => 'male athletes', 'women' => 'female athletes', 'officials' => 'team officials'];

    public function __construct(private readonly LongListChecks $long) {}

    public function longList(Submission $s): ?Submission
    {
        $p3 = Submission::withoutGlobalScope('association')
            ->where(['game_id' => $s->game_id, 'association_id' => $s->association_id, 'phase' => 3])->first();

        return $p3?->status === SubmissionStatus::Submitted ? $p3 : null;
    }

    /** Copy the submitted Long List into an empty Phase 4 submission, once: preloaded_at is claimed atomically, so nothing is ever re-copied. */
    public function preload(Submission $phase4): bool
    {
        if ($phase4->phase !== 4 || $phase4->preloaded_at !== null || ! ($p3 = $this->longList($phase4)) || $phase4->entries()->exists()) {
            return false;
        }

        return DB::transaction(function () use ($phase4, $p3) {
            $claimed = Submission::withoutGlobalScope('association')->whereKey($phase4->id)->whereNull('preloaded_at')
                ->update(['preloaded_at' => now()]);
            if ($claimed !== 1) {
                return false;
            }
            foreach ($p3->entries()->orderBy('id')->get() as $e) {
                $phase4->entries()->create($e->only(['person_id', 'game_event_id', 'game_sport_id']));
            }
            Submission::withoutGlobalScope('association')->whereKey($phase4->id)->increment('lock_version'); // open pages see a stale notice

            return true;
        });
    }

    /** @return array{0: array<int, list<string>>, 1: array<int, list<string>>} the submitted Long List [game_event_id => person ids, game_sport_id => person ids] */
    public function longListSelection(Submission $s): array
    {
        $p3 = $this->longList($s);

        return $p3 ? $this->long->selection($p3) : [[], []];
    }

    /**
     * Who may go on the Short List, per sport: athletes on the submitted Long List in any event of the sport (their Short List
     * events may differ), and the sport's Long List team officials.
     *
     * @return array{0: array<int, list<string>>, 1: array<int, list<string>>} [game_sport_id => athlete ids, game_sport_id => official ids]
     */
    public function allowed(Submission $s): array
    {
        [$athletes, $officials] = $this->longListSelection($s);
        $events = $this->long->visible($s)[1];
        $bySport = [];
        foreach ($athletes as $geId => $ids) {
            $gsId = $events[$geId]->game_sport_id;
            $bySport[$gsId] = array_values(array_unique([...$bySport[$gsId] ?? [], ...$ids]));
        }

        return [$bySport, $officials];
    }

    /** The saved Short List, restricted to people on the Long List for each sport; every Long List officials slot is present. */
    public function selection(Submission $s): array
    {
        [$allowedAthletes, $allowedOfficials] = $this->allowed($s);
        [$athletes, $officials] = $this->long->selection($s);
        $events = $this->long->visible($s)[1];
        $pickedAthletes = [];
        foreach ($athletes as $geId => $ids) {
            $pickedAthletes[$geId] = array_values(array_intersect($ids, $allowedAthletes[$events[$geId]->game_sport_id] ?? []));
        }
        $pickedOfficials = collect($allowedOfficials)->map(fn (array $ids, int $gsId) => array_values(array_intersect($officials[$gsId] ?? [], $ids)))->all();

        return [array_filter($pickedAthletes), $pickedOfficials];
    }

    /**
     * Athletes: each must be on the Long List for the event's sport (any event), active, and of the event's gender.
     * Officials: each must be on the Long List for that sport, and active.
     *
     * @param  array<int|string, mixed>  $athletes  game_event_id => person ids
     * @param  array<int|string, mixed>  $officials  game_sport_id => person ids
     * @return array<string, string>
     */
    public function errors(Submission $s, array $athletes, array $officials): array
    {
        [$allowedAthletes, $allowedOfficials] = $this->allowed($s);
        $events = $this->long->visible($s)[1];
        $people = Person::withoutGlobalScopes()->where('association_id', $s->association_id)
            ->whereKey(collect([...array_values($athletes), ...array_values($officials)])->flatten()->map(fn ($id) => (int) $id)->unique()->all())
            ->get()->keyBy('id');
        $errors = [];
        foreach (['athletes' => $athletes, 'officials' => $officials] as $kind => $picked) {
            foreach ($picked as $slot => $ids) {
                $ge = $kind === 'athletes' ? $events->get((int) $slot) : null;
                $allowed = $kind === 'athletes' ? ($allowedAthletes[$ge?->game_sport_id] ?? []) : ($allowedOfficials[(int) $slot] ?? []);
                foreach ((array) $ids as $id) {
                    $p = $people->get((int) $id);
                    // Someone deactivated after the Long List was submitted can't go on the Short List either (same message as LongListChecks).
                    $msg = match (true) {
                        $kind === 'athletes' && $ge === null => 'This event is not open to your association in this game.',
                        $p === null || ! in_array((string) $id, $allowed, true) => self::NOT_ON_LONG_LIST,
                        ! $p->is_active => "{$p->fullName()} is inactive.",
                        $ge && ! LongListChecks::genderMatches($p->gender, $ge->event->gender) => "{$ge->event->name}: {$p->fullName()} ("
                            .($p->gender?->label() ?? 'no gender').") cannot enter a {$ge->event->gender->label()} event.",
                        default => null,
                    };
                    if ($msg) {
                        $errors["$kind.$slot"] = $msg;
                        break;
                    }
                }
            }
        }

        return $errors;
    }

    /** @return list<string> */
    public function submitErrors(Submission $s): array
    {
        if (! $this->longList($s)) {
            return [self::LONG_LIST_FIRST];
        }

        return array_values($this->errors($s, ...$this->long->selection($s)));
    }

    /** @return list<array{sport: string, kind: string, count: int, max: int}> */
    public function overLimits(Submission $s, ?array $selection = null): array
    {
        [$athletes, $officials] = $selection ?? $this->long->selection($s);
        $ids = collect([...array_values($athletes), ...array_values($officials)])->flatten()->map(fn ($id) => (int) $id)->unique()->all();
        $genders = Person::withoutGlobalScopes()->where('association_id', $s->association_id)->whereKey($ids)->pluck('gender', 'id')->all();

        return self::over($this->long->visible($s)[0], $athletes, $officials, $genders);
    }

    /**
     * @param  iterable<GameSport>  $sports  with sport and gameEvents loaded
     * @param  array<int, PersonGender>  $genders  person id => gender
     * @return list<array{sport: string, game_sport_id: int, kind: string, count: int, max: int}>
     */
    public static function over(iterable $sports, array $athletes, array $officials, array $genders): array
    {
        $out = [];
        foreach ($sports as $gs) {
            $count = self::counts($gs, $athletes, $officials, $genders);
            foreach (['men' => $gs->p4_max_men, 'women' => $gs->p4_max_women, 'officials' => $gs->p4_max_officials] as $kind => $max) {
                if ($max !== null && $count[$kind] > (int) $max) {
                    $out[] = ['sport' => $gs->sport->name, 'game_sport_id' => $gs->id, 'kind' => $kind, 'count' => $count[$kind], 'max' => (int) $max];
                }
            }
        }

        return $out;
    }

    /**
     * The one Short List count per sport (limits, the PDF and the on-screen meters): distinct male and female athletes over
     * the sport's events, and distinct team officials.
     *
     * @param  array<int, PersonGender|null>  $genders  person id => gender
     * @return array{men: int, women: int, officials: int}
     */
    public static function counts(GameSport $gs, array $athletes, array $officials, array $genders): array
    {
        $people = $gs->gameEvents->flatMap(fn ($ge) => (array) ($athletes[$ge->id] ?? []))->map(fn ($id) => (int) $id)->unique();

        return [
            'men' => $people->filter(fn ($id) => ($genders[$id] ?? null) === PersonGender::Male)->count(),
            'women' => $people->filter(fn ($id) => ($genders[$id] ?? null) === PersonGender::Female)->count(),
            'officials' => collect((array) ($officials[$gs->id] ?? []))->map(fn ($id) => (int) $id)->unique()->count(),
        ];
    }

    public static function describe(array $over): string
    {
        return "{$over['sport']}: {$over['count']} ".self::KINDS[$over['kind']]." (limit {$over['max']})";
    }
}
