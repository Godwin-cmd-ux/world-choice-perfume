<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MobileReleaseAuditLog extends Model
{
    protected $table = 'mobile_release_audit_logs';

    protected $fillable = [
        'release_id', 'version', 'action', 'actor', 'actor_type', 'details', 'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
        ];
    }

    public function release()
    {
        return $this->belongsTo(MobileAppRelease::class, 'release_id');
    }
}
