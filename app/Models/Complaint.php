<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Complaint extends Model
{
    use HasUuids;

    protected $table = 'app.complaints';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'reference',
        'status',
        'urgency',
        'submission_mode',
        'branch_id',
        'title',
        'narrative',
        'fact_where',
        'fact_impact',
        'assigned_to',
    ];
}
