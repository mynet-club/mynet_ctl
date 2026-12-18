<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BundleManifest extends Model
{
    protected $table = 'bundle_manifests';

    protected $fillable = [
        'edition',
        'release_version',
        'channel',
        'sequence',
        'key_id',
        'issued_at',
        'expires_at',
        'target_key',
        'target_os',
        'target_arch',
        'target_libc',
        'target_sdk_series',
        'target_abi',
        'manifest_sha256',
        'signature',
        'file_path',
        'sig_path',
        'recommended_json',
        'optional_packages_json',
        'installers_json',
        'revocations_json',
        'paused',
        'uploaded_by',
        'status',
    ];

    protected $casts = [
        'sequence' => 'integer',
        'issued_at' => 'datetime',
        'expires_at' => 'datetime',
        'paused' => 'boolean',
        'uploaded_by' => 'integer',
        'status' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('status', 1);
    }

    public function scopeForEdition($query, string $edition)
    {
        return $query->where('edition', $edition);
    }

    public function scopeForChannel($query, string $channel)
    {
        return $query->where('channel', $channel);
    }

    /**
     * @return array<string, mixed>
     */
    public function targetArray(): array
    {
        $target = [
            'os' => $this->target_os,
            'arch' => $this->target_arch,
        ];
        if ($this->target_libc !== null && $this->target_libc !== '') {
            $target['libc'] = $this->target_libc;
        }
        if ($this->target_sdk_series !== null && $this->target_sdk_series !== '') {
            $target['sdk_series'] = $this->target_sdk_series;
        }
        if ($this->target_abi !== null && $this->target_abi !== '') {
            $target['abi'] = $this->target_abi;
        }

        return $target;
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
