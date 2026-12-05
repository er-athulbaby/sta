<?php

namespace App\Filament\Resources\Games\Tables;

use App\Enums\StaArea;
use App\Filament\Resources\Games\GameResource;
use App\Filament\Shared\AttachmentActions;
use App\Models\Game;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class GamesTable
{
    public static function configure(Table $table): Table
    {
        // No delete actions: games are never deleted.
        return $table
            ->columns([
                // The state is the 5-minute signed link (ImageColumn shows a URL as is); empty when the game has no logo.
                ImageColumn::make('logo_path')->label('Logo')->imageSize(36)->extraImgAttributes(['style' => 'object-fit: contain'])
                    ->state(fn (Game $record) => $record->logo_path ? AttachmentActions::url($record->logo_path) : null),
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('published_at')->label('Status')->badge()
                    ->state(fn (Game $record) => $record->isPublished() ? 'Published' : 'Draft')
                    ->color(fn (string $state) => $state === 'Published' ? 'success' : 'gray'),
                TextColumn::make('start_date')->date()->sortable(),
                TextColumn::make('end_date')->date()->sortable(),
                TextColumn::make('associations_count')->counts('associations')->label('Associations'),
            ])
            ->defaultSort('start_date', 'desc')
            ->recordActions([
                Action::make('dashboard')->icon('heroicon-o-table-cells')
                    ->visible(fn () => StaArea::Submissions->can())
                    ->url(fn ($record) => GameResource::getUrl('dashboard', ['record' => $record])),
                Action::make('gameFiles')->label('Game system files')->icon('heroicon-o-arrow-up-on-square')
                    ->visible(fn (Game $record) => $record->isPublished() && StaArea::GameFiles->can())
                    ->url(fn ($record) => GameResource::getUrl('export-files', ['record' => $record])),
                Action::make('reports')->icon('heroicon-o-document-chart-bar')
                    ->visible(fn () => StaArea::Reports->can())
                    ->url(fn ($record) => GameResource::getUrl('reports', ['record' => $record])),
                EditAction::make()->visible(fn ($record) => GameResource::getEditAuthorizationResponse($record)->allowed()),
            ]);
    }
}
