<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PackageIndex extends Model
{
    protected $table = 'package_indexes';

    protected $fillable = [
        'package',
        'channel',
        'sequence',
        'key_id',
        'issued_at',
        'expires_at',
        'index_sha256',
        'signature',
        'file_path',
        'sig_path',
        'revocations_json',
        'candidate_count',
        'uploaded_by',
        'status',
    ];

    protected $casts = [
        'sequence' => 'integer',
        'issued_at' => 'datetime',
        'expires_at' => 'datetime',
        'candidate_count' => 'integer',
        'uploaded_by' => 'integer',
        'status' => 'integer',
    ];

    public function candidates(): HasMany
    {
        return $this->hasMany(PackageCandidate::class, 'package_index_id');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 1);
    }

    public function scopeForPackage($query, string $package)
    {
        return $query->where('package', $package);
    }

    public function scopeForChannel($query, string $channel)
    {
        return $query->where('channel', $channel);
    }

    /**
     * @return array{keys: list<string>, artifacts: list<string>}
     */
    public function revocations(): array
    {
        $decoded = json_decode((string) $this->revocations_json, true);

        return [
            'keys' => is_array($decoded['keys'] ?? null) ? array_values($decoded['keys']) : [],
            'artifacts' => is_array($decoded['artifacts'] ?? null) ? array_values($decoded['artifacts']) : [],
        ];
    }
}
