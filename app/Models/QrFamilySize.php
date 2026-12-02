<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QrFamilySize extends Model
{
    protected $fillable = [
        'parent_id',
        'egg_size',
        'tray_count',
        'dispatched_trays',
    ];

    public function parent()
    {
        return $this->belongsTo(QrRecord::class, 'parent_id');
    }

    public function remaining(): int
    {
        return max(0, (int) $this->tray_count - (int) $this->dispatched_trays);
    }
}
