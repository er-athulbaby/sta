<?php

namespace App\Jobs;

use App\Models\GameSport;
use App\Models\Submission;
use App\Services\Phases\ShortListChecks;

/** Phase 4 PDFs, one per sport: the Long List layout (spec: "layout from the Phase 3 sample") titled Short List, plus the justification. */
class GenerateShortListPdf extends GenerateLongListPdf
{
    protected const FILE = 'short-list.pdf';

    protected const TITLE = 'Short List';

    /** As on the PdfPhase4 sample: "Weightlifting — Male: 4 of max 3", this sport's lines only. */
    protected function overLimits(Submission $s, GameSport $gs): array
    {
        $kinds = ['men' => 'Male', 'women' => 'Female', 'officials' => 'Team officials'];

        return collect(app(ShortListChecks::class)->overLimits($s))->where('game_sport_id', $gs->id)
            ->map(fn ($o) => "{$o['sport']} — {$kinds[$o['kind']]}: {$o['count']} of max {$o['max']}")->values()->all();
    }
}
