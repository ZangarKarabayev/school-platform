<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentPhotoSync extends Model
{
    public const PHOTO_UPDATES_FROM = '2026-09-01 00:00:00';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'photo_updated_at' => 'datetime',
            'sent_at' => 'datetime',
            'accepted_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }
}
