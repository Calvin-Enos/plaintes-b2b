<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Stub W0 : le modèle métier et les factories arrivent en W1+.
 */
class Complaint extends Model
{
    use HasUuids;

    protected $table = 'app.complaints';

    public $incrementing = false;

    protected $keyType = 'string';
}
