<?php

namespace App\Models;

use App\Modules\Organizations\Models\School;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use SoftDeletes;

    public const STATUS_CREATED = 'created';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'student_id',
        'school_id',
        'school_bin',
        'school_year',
        'classroom_id',
        'dish_id',
        'created_by_user_id',
        'created_by_terminal_id',
        'order_date',
        'order_time',
        'status',
        'completed_at',
        'transaction_status',
        'transaction_error',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $order): void {
            if ($order->school_id === null) {
                $student = Student::withTrashed()->find($order->student_id);
                $nextTransfer = $student?->schoolTransfers()->reorder()
                    ->whereDate('transferred_at', '>', $order->order_date->toDateString())
                    ->orderBy('transferred_at')->orderBy('id')->first();
                $order->school_id = $nextTransfer !== null ? $nextTransfer->from_school_id : $student?->school_id;
                if ($nextTransfer !== null) {
                    $order->classroom_id = $nextTransfer->from_classroom_id;
                }
            }

            if ($order->school_bin === null && $order->school_id !== null) {
                $order->school_bin = School::query()->whereKey($order->school_id)->value('bin');
            }
        });
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'completed_at' => 'datetime',
            'transaction_status' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function classroom(): BelongsTo
    {
        return $this->belongsTo(AcademicClass::class, 'classroom_id');
    }

    public function dish(): BelongsTo
    {
        return $this->belongsTo(Dish::class);
    }

    public function creatorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function creatorTerminal(): BelongsTo
    {
        return $this->belongsTo(Terminal::class, 'created_by_terminal_id');
    }
}
