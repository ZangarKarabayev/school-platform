<?php

namespace App\Services\SocialWallet;

use App\Jobs\SendSocialWalletTransactionJob;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

class FailedTransactionRetryService
{
    public function isRetryable(?string $error): bool
    {
        $error = mb_strtolower(trim($error ?? ''));

        if ($error === '') {
            return false;
        }

        if (str_contains($error, '[404]')
            && (str_contains($error, 'iin') || str_contains($error, 'иин'))
            && (str_contains($error, 'не найден') || str_contains($error, 'not found'))) {
            return false;
        }

        if (str_contains($error, '[400]')) {
            if (str_contains($error, 'указанный ваучер привязан к другой школе')) {
                return false;
            }

            if (str_contains($error, 'невозможно провести транзакцию по ваучеру со статусом')) {
                foreach (['expired', 'cancel', 'deleted'] as $status) {
                    if (str_contains($error, $status)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    public function resend(?Builder $query = null, ?int $limit = null, bool $sync = false): int
    {
        $query = ($query ?? Order::query())
            ->where('transaction_status', false)
            ->whereNotNull('transaction_error');
        $count = 0;

        $query->reorder('id')->chunkById(500, function ($orders) use (&$count, $limit, $sync): bool {
            foreach ($orders as $order) {
                if (! $this->isRetryable($order->transaction_error)) {
                    continue;
                }

                if ($sync) {
                    SendSocialWalletTransactionJob::dispatchSync($order->id);
                } else {
                    SendSocialWalletTransactionJob::dispatch($order->id);
                }

                $count++;

                if ($limit !== null && $count >= $limit) {
                    return false;
                }
            }

            return true;
        });

        return $count;
    }
}
