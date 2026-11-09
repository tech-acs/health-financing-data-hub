<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;

class ExchangeDatasetEdition extends Model
{
    use HasInstanceScope;

    public $timestamps = false;

    protected $attributes = ['last_version' => 0];

    protected $fillable = ['country_code', 'dataset_key', 'coverage', 'last_version'];
}
