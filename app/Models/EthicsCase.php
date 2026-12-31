<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Stub W0 : dossiers Éthique, table séparée app.ethics_cases.
 */
class EthicsCase extends Model
{
    use HasUuids;

    protected $table = 'app.ethics_cases';

    public $incrementing = false;

    protected $keyType = 'string';
}
