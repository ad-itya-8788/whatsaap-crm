<?php

// Ye WhatsApp message template ka record hai. Template content, header media aur Meta approval status save karta hai.

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Support\WhatsappMedia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class MessageTemplate extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'owner_id', 'name', 'category', 'language', 'header_type', 'header_content', 'header_media_url', 'header_handle',
        'body_text', 'footer_text', 'buttons', 'sample_values', 'status',
        'meta_template_id', 'rejection_reason', 'quality_score', 'submission_error', 'last_submitted_at', 'last_synced_at',
    ];

    protected $appends = [
        'approval_status', 'header_preview_url', 'header_media_configured',
        'header_media_stored', 'header_media_preview_url',
    ];

    protected $hidden = ['header_preview_path', 'header_media_type', 'header_media_mime', 'header_media_version'];

    public function scopeApproved(Builder $query): Builder
    {
        try {
            return $query->where('status', 'APPROVED');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function isApproved(): bool
    {
        try {
            return $this->status === 'APPROVED';
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function isEditableDraft(): bool
    {
        return ! $this->meta_template_id && in_array($this->status, ['DRAFT', 'REJECTED', 'DISAPPROVED'], true);
    }

    public function mediaHeaderType(): ?string
    {
        try {
            $type = strtolower((string) $this->header_type);

            return in_array($type, ['image', 'video', 'document'], true) ? $type : null;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function hasStoredHeaderMedia(): bool
    {
        $type = $this->mediaHeaderType();

        return $type !== null && $this->header_media_type === $type
            && filled($this->header_media_version) && filled($this->header_media_filename)
            && WhatsappMedia::supportsMimeType($type, (string) $this->header_media_mime);
    }

    protected function headerMediaStored(): Attribute
    {
        return Attribute::get(fn (): bool => $this->hasStoredHeaderMedia());
    }

    protected function headerMediaPreviewUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->hasStoredHeaderMedia()
            ? url('/api/app/whatsapp/templates/'.$this->getKey().'/preview').'?stored=1'
            : null);
    }

    protected function approvalStatus(): Attribute
    {
        try {
            return Attribute::get(fn (): ?string => $this->status);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    protected function headerPreviewUrl(): Attribute
    {
        try {
            return Attribute::get(fn (): ?string => $this->mediaHeaderType() === 'image'
                && ($this->header_preview_path || ($this->header_media_configured && $this->header_media_filename))
                ? url('/api/app/whatsapp/templates/'.$this->getKey().'/preview')
                : null);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    protected function headerMediaConfigured(): Attribute
    {
        try {
            return Attribute::get(fn (): bool => $this->mediaHeaderType() !== null
                && ($this->header_media_type === null || $this->header_media_type === $this->mediaHeaderType())
                && (bool) ($this->header_media_url || $this->header_media_filename));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    protected $casts = [
        'buttons' => 'array',
        'sample_values' => 'array',
        'last_submitted_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];
}
