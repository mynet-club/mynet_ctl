<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReleaseManifest extends Model
{
    protected $table = 'release_manifests';

    protected $fillable = [
        'product',
        'version',
        'channel',
        'is_stable',
        'paused',
        'manifest_sha256',
        'signature',
        'tips_kb_version',
        'tips_kb_sha256',
        'file_path',
        'sig_path',
        'uploaded_by',
        'status',
    ];

    protected $casts = [
        'is_stable' => 'boolean',
        'paused' => 'boolean',
        'uploaded_by' => 'integer',
        'status' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('status', 1);
    }

    public function scopeForProduct($query, string $product)
    {
        return $query->where('product', $product);
    }
}
