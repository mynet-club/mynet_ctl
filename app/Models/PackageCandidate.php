<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PackageCandidate extends Model
{
    protected $table = 'package_candidates';

    protected $fillable = [
        'package_index_id',
        'package',
        'index_channel',
        'channel',
        'sequence',
        'version',
        'build_id',
        'target_os',
        'target_arch',
        'target_libc',
        'target_sdk_series',
        'target_abi',
        'platform_independent',
        'size',
        'unpacked_size',
        'url',
        'sha256',
        'signature_ref',
        'manifest_sha256',
        'provides_json',
        'requires_json',
        'install_json',
        'paused',
        'revoked',
        'published_at',
    ];

    protected $casts = [
        'package_index_id' => 'integer',
        'sequence' => 'integer',
        'platform_independent' => 'boolean',
        'size' => 'integer',
        'unpacked_size' => 'integer',
        'paused' => 'boolean',
        'revoked' => 'boolean',
        'published_at' => 'datetime',
    ];

    public function packageIndex(): BelongsTo
    {
        return $this->belongsTo(PackageIndex::class, 'package_index_id');
    }

    /**
     * 还原符合 package-index-v2.schema.json 的候选条目结构。
     *
     * @return array<string, mixed>
     */
    public function toSchemaArray(bool $effectiveRevoked = false): array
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
        if ($this->platform_independent) {
            $target['platform_independent'] = true;
        }

        $provides = json_decode((string) $this->provides_json, true);
        $requires = json_decode((string) $this->requires_json, true);
        $install = json_decode((string) $this->install_json, true);

        $entry = [
            'version' => $this->version,
            'build_id' => $this->build_id,
            'channel' => $this->channel,
            'target' => $target,
            'size' => (int) $this->size,
            'unpacked_size' => (int) $this->unpacked_size,
            'url' => $this->url,
            'sha256' => $this->sha256,
            'signature_ref' => $this->signature_ref,
            'manifest_sha256' => $this->manifest_sha256,
            'provides' => is_array($provides) ? $provides : [],
            'requires' => is_array($requires) ? $requires : [],
            'install' => is_array($install) ? $install : [],
        ];

        if ($this->paused) {
            $entry['paused'] = true;
        }
        if ($this->revoked || $effectiveRevoked) {
            $entry['revoked'] = true;
        }
        if ($this->published_at !== null) {
            $entry['published_at'] = $this->published_at->utc()->format('Y-m-d\TH:i:s\Z');
        }

        return $entry;
    }
}
