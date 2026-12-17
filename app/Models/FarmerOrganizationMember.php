<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FarmerOrganizationMember extends Model
{
    use HasFactory;

    protected $fillable = [
        'farmer_organization_id',
        'member_name',
        'father_name',
        'cnic',
        'phone',
        'designation',
        'is_focal_person',
    ];

    protected function casts(): array
    {
        return [
            'farmer_organization_id' => 'integer',
            'is_focal_person' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(FarmerOrganization::class, 'farmer_organization_id');
    }
}
