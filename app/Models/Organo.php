<?php

namespace App\Models;

use App\Models\Concerns\FechasConZona;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organo extends Model
{
    use FechasConZona;

    protected $table = 'organos';

    protected $guarded = [];

    public function expedientes(): HasMany
    {
        return $this->hasMany(Expediente::class);
    }
}
