<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class EthicsCase extends Model
{
    use HasUuids;

    protected $table = 'app.ethics_cases';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'reference',
        'status',
        'submission_mode',
        'title_enc',
        'narrative_enc',
        'key_version',
    ];
}
