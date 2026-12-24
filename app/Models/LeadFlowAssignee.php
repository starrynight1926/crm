<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['flow_id', 'user_id', 'role'])]
class LeadFlowAssignee extends Model
{
    public const ROLE_OWNER = 'owner';
    public const ROLE_TELE = 'tele';
    public const ROLE_RECEPTION = 'reception';

    public function flow(): BelongsTo
    {
        return $this->belongsTo(LeadFlow::class, 'flow_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
