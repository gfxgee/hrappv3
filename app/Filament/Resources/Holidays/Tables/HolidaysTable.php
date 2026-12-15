<?php

namespace App\Filament\Resources\Holidays\Tables;

use App\Enum\HolidayDuration;
use App\Enum\HolidayType;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class HolidaysTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('date')
            ->columns([
                TextColumn::make('date')
                    ->date('D, M j, Y')
                    ->sortable(),
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('emoji')
                    ->searchable(),
                TextColumn::make('duration')
                    ->badge()
                    ->formatStateUsing(fn (HolidayDuration $state): string => $state->label()),
                TextColumn::make('type')
                    ->badge()
                    ->color(fn (HolidayType $state): string => $state === HolidayType::REGULAR ? 'primary' : 'gray')
                    ->formatStateUsing(fn (HolidayType $state): string => $state->label())
                    ->sortable(),
                ToggleColumn::make('is_active')
                    ->label('Active')
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
