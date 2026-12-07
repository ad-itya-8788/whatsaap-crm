<?php

namespace Tests\Unit;

use App\Support\WhatsappMedia;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\TestCase;

class WhatsappMediaTest extends TestCase
{
    public function test_document_over_the_whatsapp_limit_is_rejected(): void
    {
        $file = UploadedFile::fake()->create('large.pdf', 100 * 1024 + 1, 'application/pdf');

        $this->assertSame('The document file exceeds the 100 MB WhatsApp limit.', WhatsappMedia::uploadError($file, 'document'));
    }

    public function test_unsupported_image_mime_type_is_rejected(): void
    {
        $file = UploadedFile::fake()->create('animation.gif', 64, 'image/gif');

        $this->assertSame('Choose a supported image file.', WhatsappMedia::uploadError($file, 'image'));
    }
}
