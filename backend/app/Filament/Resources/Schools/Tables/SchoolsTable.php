<?php

namespace App\Filament\Resources\Schools\Tables;

use App\Jobs\SyncFaceIdStudentsJob;
use App\Services\SocialWallet\SocialWalletService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;

class SchoolsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name_ru')
                    ->label(__('admin.labels.name_ru'))
                    ->searchable()
                    ->limit(36)
                    ->tooltip(fn ($record): ?string => $record->name_ru)
                    ->grow(false)
                    ->extraAttributes([
                        'style' => 'width: 300px; min-width: 300px;',
                    ])
                    ->sortable(),
                TextColumn::make('name_kk')
                    ->label(__('admin.labels.name_kk'))
                    ->searchable()
                    ->limit(36)
                    ->tooltip(fn ($record): ?string => $record->name_kk)
                    ->grow(false)
                    ->extraAttributes([
                        'style' => 'width: 300px; min-width: 300px;',
                    ])
                    ->sortable(),
                TextColumn::make('code')
                    ->label(__('admin.labels.code'))
                    ->searchable(),
                TextColumn::make('district.name_ru')
                    ->label(__('admin.labels.district'))
                    ->sortable(),
                TextColumn::make('district.region.name_ru')
                    ->label(__('admin.labels.region'))
                    ->sortable(),
                TextColumn::make('bin')
                    ->label(__('admin.labels.bin'))
                    ->searchable(),
                TextColumn::make('assigned_terminal')
                    ->label(__('admin.labels.terminals'))
                    ->badge()
                    ->state(fn ($record): string => $record->terminals()
                        ->whereNotNull('device_id')
                        ->orderBy('id')
                        ->pluck('device_id')
                        ->map(fn ($deviceId) => trim((string) $deviceId))
                        ->filter()
                        ->unique()
                        ->implode(', ')),
                IconColumn::make('is_active')
                    ->label(__('admin.labels.active'))
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('district')
                    ->relationship('district', 'name')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => $record->display_name)
                    ->label(__('admin.labels.district')),
            ])
            ->recordActions([
                Action::make('send_to_terminal')
                    ->label('Отправить на терминал')
                    ->icon('heroicon-m-paper-airplane')
                    ->color('primary')
                    ->action(function ($record): void {
                        $deviceIds = $record->terminals()
                            ->whereNotNull('device_id')
                            ->pluck('device_id')
                            ->map(fn ($deviceId) => trim((string) $deviceId))
                            ->filter()
                            ->unique()
                            ->values();

                        if ($deviceIds->isEmpty()) {
                            Notification::make()
                                ->title('У школы нет привязанных терминалов')
                                ->warning()
                                ->send();

                            return;
                        }

                        $deviceIds->each(
                            fn (string $deviceId) => SyncFaceIdStudentsJob::dispatch($record->id, $deviceId)
                        );

                        Notification::make()
                            ->title("Постановлено в очередь терминалов: {$deviceIds->count()}")
                            ->success()
                            ->send();
                    }),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('syncMealVouchers')
                        ->label(__('social_wallet.sync_action'))
                        ->icon('heroicon-o-arrow-path')
                        ->requiresConfirmation()
                        ->modalDescription(__('social_wallet.sync_description'))
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records): void {
                            $service = app(SocialWalletService::class);
                            $completed = 0;
                            $failed = 0;
                            $created = 0;
                            $updated = 0;
                            $reset = 0;

                            foreach ($records as $school) {
                                try {
                                    $result = $service->syncActiveVouchersForSchool($school);
                                    $completed++;
                                    $created += $result['created'];
                                    $updated += $result['updated'];
                                    $reset += $result['reset'];
                                } catch (\Throwable $exception) {
                                    report($exception);
                                    $failed++;
                                    Notification::make()
                                        ->title(__('social_wallet.sync_failed'))
                                        ->body($school->display_name.' ('.$school->bin.')')
                                        ->danger()
                                        ->send();
                                }
                            }

                            Notification::make()
                                ->title(__('social_wallet.sync_finished'))
                                ->body(__('social_wallet.sync_result', compact('completed', 'failed', 'created', 'updated', 'reset')))
                                ->status($failed > 0 ? 'warning' : 'success')
                                ->send();
                        }),
                ]),
            ]);
    }
}
