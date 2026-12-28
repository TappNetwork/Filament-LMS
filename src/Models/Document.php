<?php

namespace Tapp\FilamentLms\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Tapp\FilamentLms\Database\Factories\DocumentFactory;
use Tapp\FilamentLms\Models\Traits\BelongsToTenant;
use Tapp\FilamentLms\Traits\HasMediaUrl;

/**
 * @property string|null $package_disk
 * @property string|null $package_path
 * @property string|null $package_launch_path
 * @property int|null $package_version
 */
class Document extends Model implements HasMedia
{
    use BelongsToTenant;
    use HasFactory;
    use HasMediaUrl;
    use InteractsWithMedia;
    use SoftDeletes;

    protected $guarded = [];

    protected $table = 'lms_documents';

    protected $casts = [
        'package_version' => 'integer',
    ];

    protected static function newFactory()
    {
        return DocumentFactory::new();
    }

    public function step(): MorphTo
    {
        return $this->morphTo(Step::class);
    }

    public function getTypeAttribute()
    {
        $media = $this->getFirstMedia();

        if (! $media) {
            return 'Unknown';
        }

        $mime = $media->mime_type;

        // TODO also create mime2icon and put in an enum
        $mime2label = [
            'application/pdf' => 'PDF',
        ];

        return $mime2label[$mime] ?? $mime;
    }

    /**
     * Get the preview image URL, using the 'preview' collection if available, otherwise fallback to the generated preview.
     */
    public function hasScormPackage(): bool
    {
        return $this->package_path !== null && $this->package_path !== '';
    }

    public function getScormLaunchPath(): string
    {
        return $this->package_launch_path ?: 'index_lms.html';
    }

    public function scormPackageRoot(): ?string
    {
        if (! $this->hasScormPackage()) {
            return null;
        }

        $disk = $this->package_disk ?: (string) config('filament-lms.common_cartridge_import.storage_disk', 'local');
        $configuredRoot = Storage::disk($disk)->path((string) $this->package_path);

        if (is_dir($configuredRoot)) {
            return $configuredRoot;
        }

        $legacyRoot = storage_path('app/'.$this->package_path);

        return is_dir($legacyRoot) ? $legacyRoot : null;
    }

    public function getPreviewImageUrl(): ?string
    {
        // Try preview collection first
        $previewUrl = $this->getMediaUrl('preview');
        if ($previewUrl) {
            return $previewUrl;
        }

        // Fallback: use the main file collection
        return $this->getMediaUrl('default');
    }
}
