<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentPhotoSync extends Model
{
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
