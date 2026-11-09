<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;

class DatasetDependency extends Model
{
    use HasInstanceScope;

    public $timestamps = false;

    protected $fillable = ['country_code', 'input_kind', 'input_id', 'output_kind', 'output_id'];
}
