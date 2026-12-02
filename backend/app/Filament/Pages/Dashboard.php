<?php

namespace App\Filament\Pages;

use App\Services\SocialWallet\FailedTransactionRetryService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

class Dashboard extends \Filament\Pages\Dashboard
{
    protected function getHeaderActions(): array
    {
        return [
            Action::make('resendFailedTransactions')
                ->label('Переотправить неуспешные транзакции')
                ->requiresConfirmation()
                ->modalHeading('Переотправить неуспешные транзакции?')
                ->modalDescription('Повторная отправка по всем школам. Ошибки «ИИН не найден», ваучеры Expired/Cancel/Deleted и ваучеры другой школы будут пропущены.')
                ->action(function (FailedTransactionRetryService $service): void {
                    $count = $service->resend();

                    Notification::make()
                        ->title($count > 0 ? "Передано на повторную отправку: {$count}" : 'Нет транзакций для повторной отправки')
                        ->success()
                        ->send();
                }),
        ];
    }
}
