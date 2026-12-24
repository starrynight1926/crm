<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['lead_id', 'flow_no', 'created_by_id', 'reason'])]
class LeadFlow extends Model
{
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function assignees(): HasMany
    {
        return $this->hasMany(LeadFlowAssignee::class, 'flow_id');
    }

    public function assigneeByRole(string $role): ?LeadFlowAssignee
    {
        return $this->assignees->firstWhere('role', $role);
    }
}
