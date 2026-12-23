<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PropertyDraft extends Model
{
    protected $fillable = ['data', 'created_by', 'updated_by'];

    protected $casts = ['data' => 'array'];

    public function creator()
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }
}
